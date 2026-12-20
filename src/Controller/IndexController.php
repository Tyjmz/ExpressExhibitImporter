<?php
namespace ExpressExhibitImporter\Controller;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;

class MediaResolutionException extends \RuntimeException
{
    public $status;
    public $candidateMediaIds;
    public $localItemId;
    public $mediaType;
    public $equivalentMediaCandidates;
    public $attachmentIndex;
    public $remoteFileId;
    public $remoteItemId;
    public function __construct($message,$status,$localItemId,array $candidateMediaIds=[],$mediaType='image',array $equivalentMediaCandidates=[],$attachmentIndex=null,$remoteFileId=null,$remoteItemId=null)
    {
        parent::__construct($message);
        $this->status=$status;
        $this->localItemId=(int)$localItemId;
        $this->candidateMediaIds=array_values(array_unique(array_map('intval',$candidateMediaIds)));
        $this->mediaType=$mediaType;
        $this->equivalentMediaCandidates=$equivalentMediaCandidates;
        $this->attachmentIndex=$attachmentIndex;
        $this->remoteFileId=$remoteFileId;
        $this->remoteItemId=$remoteItemId;
    }
}

class RemoteFileOwnershipException extends \RuntimeException {}
class MapRequestLimitException extends \RuntimeException {}

class SourceRateLimitException extends \RuntimeException
{
    public $retryAt;
    public function __construct($message,$retryAt=null)
    {
        parent::__construct($message);
        $this->retryAt=$retryAt;
    }
}

class IndexController extends AbstractActionController
{
    private $db;
    private $api;
    private $mediaMetadataCache=[];
    private $fileApiRequests=0;
    private $mapRequestBudgetActive=false;
    private $mapMarkersProcessed=0;
    private $mapDeadline=null;
    private $documentCache=[];
    private static $lastSourceRequestAt=null;
    private $lastMediaResolutions=[];
    private $lastMapResolutions=[];
    private $purifier;
    private $fileStore;
    private $pdfFallbackStarted=null;
    private $pdfFallbackRequests=0;
    private $pdfFallbackBytes=0;
    private $pdfFallbackActive=false;
    private $imageChecksumCache=[];
    private $imageChecksumElapsed=0;
    private $imageChecksumStarted=null;
    private $moduleManager;
    public function __construct($db, $api, $purifier=null, $fileStore=null, $moduleManager=null) { $this->db = $db; $this->api = $api; $this->purifier = $purifier; $this->fileStore=$fileStore; $this->moduleManager = $moduleManager; }
    public function indexAction()
    {
        $this->mediaMetadataCache=[];
        $this->fileApiRequests=0;
        $this->mapRequestBudgetActive=false;
        $this->mapMarkersProcessed=0;
        $this->mapDeadline=null;
        $this->documentCache=[];
        $this->pdfFallbackStarted=null;
        $this->pdfFallbackRequests=0;
        $this->pdfFallbackBytes=0;
        $this->imageChecksumElapsed=0;
        $this->imageChecksumStarted=null;
        $source = trim((string)$this->params()->fromQuery('source', 'https://rnp.omeka.net'));
        $remote = (string)$this->params()->fromQuery('remote_id', '308');
        $mode = $this->params()->fromQuery('mode', '');
         $siteId=0; $path=''; $batch = null; $batchCreated = []; $sites = []; $plan = null; $created = null; $token = '';
        $navPlan = null; $navSaved = false; $error = null; $matches = []; $exhibits = []; $notes = []; $preview = null;
        $reportedExhibitCount = null;
        $equivalentMediaCandidates=[]; $equivalentMediaAttachmentIndex=null; $equivalentMediaRemoteFileId=null; $equivalentMediaRemoteItemId=null;
        $equivalentMediaChoices=[];
        $excludedEmptyPages=[];
        try {
            if (!preg_match('~^https://([a-z0-9][a-z0-9-]*\.omeka\.net)/?$~iD', $source, $m)) {
                throw new \RuntimeException('Enter an HTTPS Omeka.net site root (no path or API key).');
            }
            $host = strtolower($m[1]); $source = 'https://' . $host;
            $session = new \Laminas\Session\Container('express_exhibit_importer');
            if (!$session->token) $session->token = bin2hex(random_bytes(32));
            $token = $session->token;
            $cooldowns=$session->sourceRateLimits ?? [];
            if (in_array($mode,['discover','pages','preview','create','batch','batch-create','navigation','navigation-save'],true)
                && isset($cooldowns[$host]) && $cooldowns[$host]['until']>time()) {
                throw new SourceRateLimitException($cooldowns[$host]['message'],$cooldowns[$host]['until']);
            }
            if (in_array($mode,['navigation','navigation-save'],true)) {
                $path=$this->validExhibit((string)$this->params()->fromQuery('exhibit',''));
                $save=$mode==='navigation-save';
                $siteId=(int)($save?$this->params()->fromPost('site_id'):$this->params()->fromQuery('site_id',0));
                foreach ($this->api->search('sites')->getContent() as $site) if (!$site->isPublic()) $sites[]=$site;
                if ($siteId) {
                    $site=$this->api->read('sites',$siteId)->getContent();
                    if ($site->isPublic()) throw new \RuntimeException('Only private sites allowed.');
                    $navPlan=$this->navigationPlan($host,$path,$source,$siteId);
                    if ($save) {
                        if (!$this->getRequest()->isPost() || !hash_equals($token,(string)$this->params()->fromPost('token','')) || $this->params()->fromPost('confirm')!=='yes' || !hash_equals($navPlan['fingerprint'],(string)$this->params()->fromPost('fingerprint',''))) throw new \RuntimeException('Confirmation invalid or navigation changed. Preview again.');
                        if ($navPlan['changed']) $this->api->update('sites',$siteId,['o:navigation'=>$navPlan['navigation']],[],['isPartial'=>true]);
                        $navSaved=true; unset($session->token);
                    }
                }
            } elseif (in_array($mode,['batch','batch-create'],true)) {
                $path=$this->validExhibit((string)$this->params()->fromQuery('exhibit',''));
                if (!preg_match('~^/exhibits/show/[^/]+$~D',$path)) throw new \RuntimeException('Select an exhibition root.');
                $siteId=(int)($mode==='batch-create'?$this->params()->fromPost('site_id'):$this->params()->fromQuery('site_id',0));
                $equivalentMediaChoices=$mode==='batch-create'
                    ? $this->params()->fromPost('equivalent_media_choices',[])
                    : $this->params()->fromQuery('equivalent_media_choices',[]);
                $excludedEmptyPages=$mode==='batch-create'
                    ? $this->params()->fromPost('exclude_empty_pages',[])
                    : $this->params()->fromQuery('exclude_empty_pages',[]);
                foreach ($this->api->search('sites')->getContent() as $site) if (!$site->isPublic()) $sites[]=$site;
                if ($siteId) {
                    $site=$this->api->read('sites',$siteId)->getContent();
                    if ($site->isPublic()) throw new \RuntimeException('Only private sites allowed.');
                    if ($mode==='batch-create' && (!$this->getRequest()->isPost() || !hash_equals($token,(string)$this->params()->fromPost('token','')) || $this->params()->fromPost('confirm')!=='yes')) throw new \RuntimeException('Invalid confirmation.');
                    $batch=$this->batchPlan($host,$path,$source,$siteId,$equivalentMediaChoices,$excludedEmptyPages);
                    if ($mode==='batch-create') {
                        self::assertBatchReady($batch,(string)$this->params()->fromPost('fingerprint',''));
                        if ($batch['requires_embed_review'] && $this->params()->fromPost('review_embeds')!=='yes') throw new \RuntimeException('Review and explicitly approve every external embed and map or static map fallback before creating pages.');
                        if ($batch['requires_empty_page_review'] && $this->params()->fromPost('allow_empty_pages')!=='yes') throw new \RuntimeException('Explicitly approve creation of title-only pages for structurally empty source containers.');
                        if ($batch['requires_equivalent_media_review'] && $this->params()->fromPost('review_equivalent_media')!=='yes') throw new \RuntimeException('Explicitly confirm every checksum-verified equivalent media selection before creating pages.');
                        unset($session->token);
                        foreach ($batch['rows'] as $row) {
                            if (!empty($row['excluded_empty_page'])) continue;
                            $p=$row['plan'];
                            if ($this->db->fetchOne('SELECT id FROM site_page WHERE site_id=? AND slug=?',[$siteId,$p['slug']])) throw new \RuntimeException('Page conflict during creation.');
                            $page=$this->api->create('site_pages',['o:site'=>['o:id'=>$siteId],'o:title'=>$row['title'],'o:slug'=>$p['slug'],'o:layout'=>'grid','o:layout_data'=>$p['layout_data'],'o:block'=>$p['blocks']])->getContent();
                            $batchCreated[]=['id'=>$page->id(),'title'=>$row['title']];
                        }
                    }
                }
            } elseif ($mode === 'create') {
                if (!$this->getRequest()->isPost() || !hash_equals($token, (string)$this->params()->fromPost('token',''))) throw new \RuntimeException('Invalid confirmation token. Return to preview.');
                if ($this->params()->fromPost('confirm') !== 'yes') throw new \RuntimeException('Confirm page creation first.');
                $path = (string)$this->params()->fromQuery('page','');
                $preview = $this->preview($host,$this->validPage($path),$source);
                $equivalentMediaChoices=$this->params()->fromPost('equivalent_media_choices',[]);
                $plan = $this->plan($preview,$equivalentMediaChoices);
                if ($plan['requires_embed_review'] && $this->params()->fromPost('review_embeds')!=='yes') throw new \RuntimeException('Review and explicitly approve every external embed and map or static map fallback before creating the page.');
                if ($plan['requires_empty_page_review'] && $this->params()->fromPost('allow_empty_page')!=='yes') throw new \RuntimeException('Explicitly approve creation of a title-only page for the structurally empty source container.');
                if ($plan['requires_equivalent_media_review'] && $this->params()->fromPost('review_equivalent_media')!=='yes') throw new \RuntimeException('Explicitly confirm every checksum-verified equivalent media selection before creating the page.');
                if (!hash_equals($plan['fingerprint'], (string)$this->params()->fromPost('fingerprint',''))) throw new \RuntimeException('Source or mapping changed. Preview again.');
                $site = $this->api->read('sites',(int)$this->params()->fromPost('site_id'))->getContent();
                if ($site->isPublic()) throw new \RuntimeException('Only private destination sites are allowed in this prototype.');
                $slug = $plan['slug'];
                if ($this->db->fetchOne('SELECT id FROM site_page WHERE site_id = ? AND slug = ?',[$site->id(),$slug])) throw new \RuntimeException('A page with this slug already exists. No page created.');
                $created = $this->api->create('site_pages',['o:site'=>['o:id'=>$site->id()],'o:title'=>$preview['title'],'o:slug'=>$slug,'o:layout'=>'grid','o:layout_data'=>$plan['layout_data'],'o:block'=>$plan['blocks']])->getContent();
                unset($session->token);
            } elseif ($mode === 'match') {
                if (!ctype_digit($remote) || (int)$remote < 1 || strlen($remote)>10) throw new \RuntimeException('Enter a positive original item ID.');
                $matches = $this->db->fetchAllAssociative('SELECT DISTINCT r.item_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.endpoint IN (?, ?) AND r.remote_type = ? AND r.remote_id = ?', [$source.'/api', $source.'/api/', 'item', (int)$remote]);
            } elseif ($mode === 'discover') {
                $discovery = $this->discoverExhibitions($host,$source);
                $exhibits = $discovery['exhibits'];
                $reportedExhibitCount = $discovery['reported_count'];
                $notes = array_merge($notes,$discovery['notes']);
                if ($reportedExhibitCount !== null && count($exhibits) < $reportedExhibitCount) {
                    $notes[]='Warning: discovery is incomplete. The source reports '.$reportedExhibitCount.' exhibitions, but '.count($exhibits).' were successfully discovered.';
                } elseif ($discovery['network_error']) {
                    $notes[]='Warning: discovery encountered a network or directory error; the displayed count may be incomplete.';
                } elseif (!$exhibits) {
                    $notes[]='No exhibit links detected. The directory may use a different layout.';
                }
             } elseif ($mode === 'preview') {
                $path = (string)$this->params()->fromQuery('page','');
                if (!preg_match('~^/exhibits/show/[a-zA-Z0-9_%.-]+(?:/[a-zA-Z0-9_%.-]+)*/?$~D',$path) || preg_match('~(?:^|/)(?:\.|\.\.)(?:/|$)~',$path)) throw new \RuntimeException('Invalid exhibit page path.');
                $preview = $this->preview($host,$path,$source);
                try {
                    $equivalentMediaChoices=$this->params()->fromQuery('equivalent_media_choices',[]);
                    $plan = $this->plan($preview,$equivalentMediaChoices);
                    foreach ($this->api->search('sites')->getContent() as $site) if (!$site->isPublic()) $sites[] = $site;
                } catch (SourceRateLimitException $e) { throw $e; }
                catch (\Throwable $e) {
                    $notes[] = 'Creation unavailable: '.$e->getMessage();
                    if ($e instanceof MediaResolutionException) {
                        $equivalentMediaCandidates=$e->equivalentMediaCandidates;
                        $equivalentMediaAttachmentIndex=$e->attachmentIndex;
                        $equivalentMediaRemoteFileId=$e->remoteFileId;
                        $equivalentMediaRemoteItemId=$e->remoteItemId;
                    }
                }
            } elseif ($mode === 'pages') {
                $path = (string)$this->params()->fromQuery('exhibit','');
                if (!preg_match('~^/exhibits/show/[a-zA-Z0-9_%.-]+$~D',$path)) throw new \RuntimeException('Invalid exhibit path.');
                $doc=$this->document($host,$path,$resolvedPath);
                $pages=$this->exhibitionPages($doc,$host,$path,$resolvedPath,false);
                foreach ($pages as $p=>$label) $exhibits[]=['title'=>$label,'url'=>$source.$p];
                $notes[]='Page links are candidates in document order; hierarchy and completeness are not yet verified.';
            }
        } catch (SourceRateLimitException $e) {
            if (isset($session,$host) && $e->retryAt!==null && $e->retryAt>time()) {
                $cooldowns=$session->sourceRateLimits ?? [];
                $cooldowns[$host]=['until'=>$e->retryAt,'message'=>$e->getMessage()];
                $session->sourceRateLimits=$cooldowns;
            }
            $error=$e->getMessage();
        } catch (\Throwable $e) { $error = $e instanceof \Doctrine\DBAL\Exception ? 'Mapping lookup failed. Verify Classic Importer is installed and its tables exist.' : $e->getMessage(); }
        $view=new ViewModel(compact('source','remote','mode','error','matches','exhibits','reportedExhibitCount','notes','preview','sites','plan','created','token','batch','batchCreated','siteId','path','navPlan','navSaved','equivalentMediaCandidates','equivalentMediaAttachmentIndex','equivalentMediaRemoteFileId','equivalentMediaRemoteItemId','equivalentMediaChoices'));
        $view->setTemplate('express-exhibit-importer/admin/index/index'); return $view;
    }
    public function discoverExhibitions($host,$source,$fetchDocument=null)
    {
        $queue=['/exhibits/browse']; $seen=[]; $found=[]; $reportedCount=null; $notes=[]; $networkError=false;
        while ($queue && count($seen)<20) {
            $path=array_shift($queue);
            if (isset($seen[$path])) continue;
            $seen[$path]=true;
            try {
                $resolvedPath=$path;
                $doc=$fetchDocument ? $fetchDocument($host,$path) : $this->document($host,$path,$resolvedPath);
            } catch (SourceRateLimitException $e) { throw $e;
            } catch (\Throwable $e) {
                $networkError=true;
                $notes[]='Directory request failed for '.$path.': '.$e->getMessage();
                if ($path === '/exhibits/browse' && !in_array('/exhibits',$queue,true) && !isset($seen['/exhibits'])) $queue[]='/exhibits';
                continue;
            }
            if ($reportedCount===null) $reportedCount=self::extractSourceReportedCount($doc);
            foreach (self::extractExhibitionLinks($doc,$host,$resolvedPath) as $exhibit) {
                if (count($found)>=100) break;
                $found[$exhibit['path']]=$exhibit['title'];
            }
            foreach (self::extractDirectoryPageLinks($doc,$host,$resolvedPath) as $page) {
                if (!isset($seen[$page]) && !in_array($page,$queue,true)) $queue[]=$page;
            }
        }
        if (count($seen)>=20 && $queue) $notes[]='Directory scan capped at 20 pages.';
        if (count($found)>=100) $notes[]='Results capped at 100 exhibitions.';
        $exhibits=[];
        foreach ($found as $exhibitPath=>$title) {
            $exhibits[]=['title'=>$title,'url'=>$source.$exhibitPath];
        }
        return ['exhibits'=>$exhibits,'reported_count'=>$reportedCount,'notes'=>$notes,'network_error'=>$networkError];
    }
    public static function normalizeExhibitPath($href,$host,$basePath='/exhibits/browse')
    {
        $href=trim((string)$href);
        if ($href==='') return null;
        if (preg_match('~[\x00-\x20\\\\]~',$href)) return null;
        $parts=parse_url($href);
        if ($parts===false || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) return null;
        if (isset($parts['host'])) {
            if (strtolower($parts['host'])!==strtolower($host) || (($parts['scheme']??'') !== '' && strtolower($parts['scheme'])!=='https')) return null;
        } elseif (isset($parts['scheme'])) {
            return null;
        }
        $path=$parts['path']??'';
        if ($path==='') return null;
        if ($path[0] !== '/') {
            $basePath=parse_url($basePath,PHP_URL_PATH) ?: '/';
            $baseDir=rtrim(str_replace('\\','/',substr($basePath,-1)==='/' ? $basePath : dirname($basePath)),'/');
            $path=($baseDir==='/'?'':''.$baseDir.'/').$path;
        }
        $path=preg_replace('~/+~','/',$path);
        $segments=[];
        foreach (explode('/',trim($path,'/')) as $segment) {
            if ($segment==='') continue;
            if ($segment==='.' ) continue;
            if ($segment==='..') { array_pop($segments); continue; }
            $segments[]=$segment;
        }
        $path='/'.implode('/',$segments);
        if (isset($parts['query']) && $parts['query']!=='' ) $path.='?'.$parts['query'];
        return $path;
    }
    public static function extractExhibitionLinks(\DOMDocument $doc,$host,$basePath='/exhibits/browse')
    {
        $found=[];
        foreach ($doc->getElementsByTagName('a') as $anchor) {
            $href=$anchor->getAttribute('href');
            $path=self::normalizeExhibitPath($href,$host,$basePath);
            if ($path===null) continue;
            $path=parse_url($path,PHP_URL_PATH) ?: '';
            if (!preg_match('~^/exhibits/show/[A-Za-z0-9_%.-]+/?$~D',$path)) continue;
            $path=rtrim($path,'/');
            if (preg_match('~(?:^|/)(?:\.{1,2})(?:/|$)~',$path)) continue;
            $title=trim(preg_replace('/\s+/u',' ',trim($anchor->textContent)));
            if ($title==='') continue;
            if (!isset($found[$path])) $found[$path]=$title;
        }
        $results=[];
        foreach ($found as $path=>$title) $results[]=['path'=>$path,'title'=>$title];
        return $results;
    }
    public static function extractDirectoryPageLinks(\DOMDocument $doc,$host,$basePath='/exhibits/browse')
    {
        $pages=[];
        foreach ($doc->getElementsByTagName('a') as $anchor) {
            $href=$anchor->getAttribute('href');
            $path=self::normalizeExhibitPath($href,$host,$basePath);
            if ($path===null) continue;
            $parts=parse_url($path);
            $directoryPath=$parts['path']??'';
            $query=$parts['query']??'';
            if (!preg_match('~^/exhibits(?:/browse)?/?$~D',$directoryPath)) continue;
            parse_str($query,$params);
            if (!isset($params['page']) || !is_string($params['page']) && !is_int($params['page'])) continue;
            if (!preg_match('/^[1-9][0-9]*$/D',(string)$params['page'])) continue;
            $normalized=$directoryPath.'?page='.(int)$params['page'];
            if (!in_array($normalized,$pages,true)) $pages[]=$normalized;
        }
        return $pages;
    }
    public static function extractSourceReportedCount(\DOMDocument $doc)
    {
        $body=$doc->getElementsByTagName('body')->item(0);
        $text=$body ? ' '.$body->textContent.' ' : ' ';
        $text=preg_replace('/\s+/u',' ',trim($text));
        $patterns=[
            '~\b([0-9]{1,4})\s+(?:exhibitions?|exhibits)\b~iu',
            '~\b(?:exhibitions?|exhibits)\s*\(?\s*([0-9]{1,4})\s*\)?\b~iu',
            '~\b(?:of|total)\s+([0-9]{1,4})(?:\s+(?:exhibitions?|exhibits))?\b~iu',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern,$text,$match)) {
                $count=(int)$match[1];
                if ($count>0 && $count<=100000) return $count;
            }
        }
        return null;
    }
    private function navigationPlan($host,$path,$source,$siteId)
    {
        $doc=$this->document($host,$path,$resolvedPath); $first=rtrim($resolvedPath,'/');
        $paths=$this->exhibitionPages($doc,$host,$path,$resolvedPath,true);
        if (count($paths)<($first===$path?2:1) || count($paths)>12) throw new \RuntimeException('Navigation requires up to 12 discovered pages, including at least one content page.');
        $rows=[]; $nodes=[];
        foreach (array_keys($paths) as $p) {
            $slug='eei-'.substr(strtolower(preg_replace('~[^a-zA-Z0-9-]+~','-',str_replace('/','-',substr($p,strlen('/exhibits/show/'))))),0,80).'-'.substr(hash('sha256',$source.$p),0,10);
            $row=$this->db->fetchAssociative('SELECT id,title,is_public FROM site_page WHERE site_id=? AND slug=?',[$siteId,$slug]);
            if (!$row) throw new \RuntimeException('Missing batch-imported page: '.$slug);
            $rows[]=$row; $nodes[]=['type'=>'page','data'=>['id'=>(int)$row['id'],'is_public'=>(int)$row['is_public'],'label'=>''],'links'=>[]];
        }
        $root=array_shift($nodes); $root['links']=$nodes;
        $raw=$this->db->fetchOne('SELECT navigation FROM site WHERE id=?',[$siteId]);
        $nav=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($nav)) throw new \RuntimeException('Invalid existing navigation.');
        $ids=array_map(fn($r)=>(int)$r['id'],$rows);
        $result=self::mergeNavigation($nav,$root,$ids);
        return ['rows'=>$rows,'navigation'=>$result,'changed'=>$result!==$nav,'fingerprint'=>hash('sha256',json_encode([$siteId,$nav,$rows,$result],JSON_THROW_ON_ERROR))];
    }
    public static function mergeNavigation(array $nav,array $root,array $ids): array
    {
        $hits=[]; $walk=function($links) use (&$walk,&$hits,$ids) {
            foreach ($links as $node) {
                if (($node['type']??null)==='page' && in_array((int)($node['data']['id']??0),$ids,true)) $hits[]=(int)$node['data']['id'];
                $walk($node['links']??[]);
            }
        }; $walk($nav);
        if (!$hits) { $nav[]=$root; return $nav; }
        // Preserve customized labels and unrelated children; never rearrange existing links.
        foreach ($nav as $node) {
            if (($node['type']??null)!=='page' || (int)($node['data']['id']??0)!==$ids[0]) continue;
            $children=[]; foreach ($node['links']??[] as $child) if (($child['type']??null)==='page' && in_array((int)($child['data']['id']??0),$ids,true)) $children[]=(int)$child['data']['id'];
            if ($children===array_slice($ids,1) && count($hits)===count($ids)) return $nav;
        }
        throw new \RuntimeException('Existing exhibition links conflict with proposed hierarchy. Review navigation manually; nothing changed.');
    }
    private function batchPlan($host,$path,$source,$siteId,$equivalentMediaChoices=[],$excludedEmptyPages=[])
    {
        if (!is_array($equivalentMediaChoices)) throw new \RuntimeException('Equivalent media selections are invalid; run preflight again.');
        if (!is_array($excludedEmptyPages)) throw new \RuntimeException('Empty-page exclusions are invalid; run preflight again.');
        $choiceKeys=[];
        foreach ($equivalentMediaChoices as $choiceKey=>$choices) {
            if (!is_string($choiceKey) || !preg_match('~^[a-f0-9]{64}$~D',$choiceKey) || !is_array($choices)) {
                throw new \RuntimeException('Equivalent media selections are invalid; run preflight again.');
            }
            $choiceKeys[$choiceKey]=true;
        }
        $doc=$this->document($host,$path,$resolvedPath); $first=rtrim($resolvedPath,'/');
        $paths=$this->exhibitionPages($doc,$host,$path,$resolvedPath,true);
        if (count($paths)>12) throw new \RuntimeException('Batch is limited to 12 discovered pages.');
        if (count($paths)<($first===$path?2:1)) {
            if ($first===$path) {
                $rootPreview=$this->preview($host,$this->validExhibit($path),$source);
                if (!empty($rootPreview['empty_source']) && empty($rootPreview['embeds'])) {
                    throw new \RuntimeException('This exhibition appears structurally empty: no substantive narrative or child-page navigation was discovered. Verify the source manually; an undiscovered page structure is still possible.');
                }
            }
            throw new \RuntimeException('No content pages were discovered. Page discovery may have missed child-page navigation; verify the source exhibition before importing.');
        }
        $rows=[]; $blocked=false; $slugs=[]; $requiresEmbedReview=false; $requiresEmptyPageReview=false;
        foreach (array_keys($paths) as $p) {
            $choiceKey=hash('sha256',$p);
            $row=['title'=>$p,'url'=>$source.$p,'choice_key'=>$choiceKey,'plan'=>null,'error'=>null,'media_candidates'=>[],'equivalent_media_candidates'=>[],'equivalent_media_attachment_index'=>null,'equivalent_remote_file_id'=>null,'equivalent_remote_item_id'=>null,'media_resolution_status'=>null,'media_type'=>null,'local_item_id'=>null,'media_resolutions'=>[],'map_resolutions'=>[],'embeds'=>[],'standalone_attachments'=>[],'unsupported_media'=>[],'external_images'=>[]];
            $this->lastMediaResolutions=[];
            $this->lastMapResolutions=[];
            try {
                $preview=$this->preview($host,$p===$path?$this->validExhibit($p):$this->validPage($p),$source); $row['title']=$preview['title'];
                $row['embeds']=$preview['embeds'];
                foreach ($preview['blocks'] as $sourceBlock) array_push($row['external_images'],...($sourceBlock['external_images']??[]));
                $row['standalone_attachments']=$preview['standalone_attachments']??[];
                foreach ($preview['blocks'] as $sourceBlock) array_push($row['unsupported_media'],...($sourceBlock['unsupported_media']??[]));
                if (rtrim(parse_url($preview['resolved_url'],PHP_URL_PATH),'/')!==$p) throw new \RuntimeException('Page redirects to another candidate path; review the source before importing.');
                if ($p===$path && $preview['selector']!=='//*[@id="exhibit-blocks"]') {
                    if (!empty($equivalentMediaChoices[$choiceKey])) throw new \RuntimeException('Equivalent media selection does not belong to an attachment; run preflight again.');
                    foreach ($preview['standalone_attachments'] as $attachment) {
                        if ($attachment['type']==='object') throw new \RuntimeException('Landing-page paragraph extraction cannot preserve object attachments; review the source.');
                    }
                    foreach ($preview['blocks'] as $blockIndex=>$sourceBlock) {
                        foreach ($sourceBlock['attachments'] as $attachment) {
                            if (array_key_exists('object_position_valid',$attachment)) throw new \RuntimeException($this->blockDiagnostic($blockIndex+1,$sourceBlock,'Landing-page paragraph extraction cannot preserve PDF object attachments; review the source.'));
                        }
                        foreach ($sourceBlock['unsupported_media'] as $media) {
                            if ($media['type']==='object') throw new \RuntimeException($this->blockDiagnostic($blockIndex+1,$sourceBlock,'Landing-page paragraph extraction cannot preserve object attachments; review the source.'));
                        }
                        if (preg_match('~(?:^|\s)layout-geolocation-map(?:\s|$)~',$sourceBlock['layout'])) {
                            throw new \RuntimeException($this->blockDiagnostic($blockIndex+1,$sourceBlock,'Landing-page paragraph extraction cannot preserve interactive map content; import and review this map as a content page.'));
                        }
                        if (!empty($sourceBlock['attachments']) || !empty($sourceBlock['unsupported_media'])) {
                            throw new \RuntimeException($this->blockDiagnostic($blockIndex+1,$sourceBlock,'Landing narrative contains archival or unsupported media outside a supported content layout; review it as a content page.'));
                        }
                    }
                    $xp=new \DOMXPath($doc); $root=null;
                    foreach (['//*[@id="content"]','//main','//*[@id="exhibit"]'] as $query) {
                        $root=$xp->query($query)->item(0);
                        if ($root) break;
                    }
                    if (!$root || !$preview['title']) throw new \RuntimeException('Landing content not found.');
                    $landingWarnings=[];
                    $externalImages=[];
                    $html=$this->landingNarrativeHtml($root,$preview['title'],$host,$preview['text_context'],$landingWarnings,$externalImages);
                    $row['external_images']=$externalImages;
                    $landingHasText=trim(strip_tags($html))!=='';
                    $landingEmbeds=$preview['embeds'];
                    foreach ($landingEmbeds as $embed) $html.=$this->embedFallbackHtml($embed);
                    if (!trim(strip_tags($html))) throw new \RuntimeException('Landing narrative not found.');
                    $grid=['grid_columns'=>'12','template_name'=>'','grid_column_gap'=>'10','grid_row_gap'=>'10'];
                    $plan=['layout_data'=>$grid,'blocks'=>[$this->gridBlock(['o:layout'=>'pageTitle','o:data'=>[]],12),$this->gridBlock(['o:layout'=>'html','o:data'=>['html'=>$html]],12)],'warnings'=>$landingWarnings];
                    if ($externalImages) $plan['warnings'][]='External landing-page images were not downloaded and are represented by accessible disclosures; review the original page.';
                    $plan['requires_embed_review']=(bool)$landingEmbeds;
                    foreach ($landingEmbeds as $embed) $plan['warnings'][]=$embed['valid']?$embed['provider'].' content is represented by a reviewed, accessible link; native iframe rendering is not supported by this importer.':'Unsupported external embed detected; its interactive content was not imported.';
                    if ($landingEmbeds) $plan['warnings'][]='Administrator review and explicit approval are required before creating a page containing external embed fallbacks.';
                    if (!$landingHasText && $landingEmbeds && !count(array_filter($landingEmbeds,fn($embed)=>$embed['valid']))) throw new \RuntimeException('No importable substantive content remains; unsupported or empty source content cannot create a title-only page.');
                } else $plan=$this->plan($preview,$equivalentMediaChoices[$choiceKey]??[]);
                $requiresEmbedReview=$requiresEmbedReview || !empty($plan['requires_embed_review']);
                $excludedEmpty=!empty($plan['requires_empty_page_review']) && (($excludedEmptyPages[$choiceKey]??'')==='yes');
                if ($excludedEmpty) {
                    $row['excluded_empty_page']=true;
                    $row['title']=$preview['title'] ?? $row['title'];
                    $row['plan']=null;
                    $row['diagnostic_blocks']=[];
                    $row['media_resolutions']=[];
                    $row['map_resolutions']=$plan['map_resolutions']??[];
                    $rows[]=$row;
                    continue;
                }
                $requiresEmptyPageReview=$requiresEmptyPageReview || !empty($plan['requires_empty_page_review']);
                $plan['slug']='eei-'.substr(strtolower(preg_replace('~[^a-zA-Z0-9-]+~','-',str_replace('/','-',substr($p,strlen('/exhibits/show/'))))),0,80).'-'.substr(hash('sha256',$source.$p),0,10);
                if (isset($slugs[$plan['slug']]) || $this->db->fetchOne('SELECT id FROM site_page WHERE site_id=? AND slug=?',[$siteId,$plan['slug']])) throw new \RuntimeException('Destination slug already exists.');
                $slugs[$plan['slug']]=true; $row['plan']=$plan; $row['diagnostic_blocks']=self::diagnosticBlocks($plan['blocks']); $row['media_resolutions']=$plan['media_resolutions']??[]; $row['map_resolutions']=$plan['map_resolutions']??[];
            } catch (SourceRateLimitException $e) { throw $e;
            } catch (\Throwable $e) {
                $row['error']=$e->getMessage();
                $row['media_resolutions']=$this->lastMediaResolutions;
                $row['map_resolutions']=$this->lastMapResolutions;
                if ($e instanceof MediaResolutionException) {
                    $row['media_candidates']=$e->candidateMediaIds;
                    $row['equivalent_media_candidates']=$e->equivalentMediaCandidates;
                    $row['equivalent_media_attachment_index']=$e->attachmentIndex;
                    $row['equivalent_remote_file_id']=$e->remoteFileId;
                    $row['equivalent_remote_item_id']=$e->remoteItemId;
                    $row['media_resolution_status']=$e->status;
                    $row['media_type']=$e->mediaType;
                    $row['local_item_id']=$e->localItemId;
                }
                $blocked=true;
            }
            $rows[]=$row;
        }
        foreach (array_keys($choiceKeys) as $choiceKey) {
            if (!array_filter($rows,fn($row)=>$row['choice_key']===$choiceKey)) {
                throw new \RuntimeException('Equivalent media selection does not belong to a discovered page; run preflight again.');
            }
        }
        foreach (array_keys($excludedEmptyPages) as $choiceKey) {
            if (!is_string($choiceKey) || !preg_match('~^[a-f0-9]{64}$~D',$choiceKey)
                || ($excludedEmptyPages[$choiceKey]??'')!=='yes'
                || !array_filter($rows,fn($row)=>$row['choice_key']===$choiceKey && !empty($row['excluded_empty_page']))) {
                throw new \RuntimeException('Empty-page exclusion is invalid or does not belong to a genuinely empty page.');
            }
        }
        $fingerprintRows=$rows;
        foreach ($fingerprintRows as &$row) {
            foreach ($row['embeds'] as &$embed) {
                $embed['source_hash']=$embed['fingerprint_source_hash'];
                unset($embed['fingerprint_source_hash']);
            }
            unset($embed);
        }
        unset($row);
        $requiresEquivalentMediaReview=(bool)array_filter($rows,fn($row)=>!empty($row['plan']['requires_equivalent_media_review']));
        return ['rows'=>$rows,'blocked'=>$blocked,'requires_embed_review'=>$requiresEmbedReview,'requires_empty_page_review'=>$requiresEmptyPageReview,'requires_equivalent_media_review'=>$requiresEquivalentMediaReview,'fingerprint'=>hash('sha256',json_encode([$siteId,$fingerprintRows,$requiresEmbedReview,$requiresEmptyPageReview,$requiresEquivalentMediaReview],JSON_THROW_ON_ERROR))];
    }
    private static function assertBatchReady(array $batch,string $fingerprint): void
    {
        if ($batch['blocked']) throw new \RuntimeException('Preflight is now blocked. Review the current page errors below; no pages were created.');
        if (!hash_equals($batch['fingerprint'],$fingerprint)) throw new \RuntimeException('Preflight changed since your review. Run preflight again; no pages were created.');
    }
    private function exhibitionPages($doc,$host,$path,$resolvedPath,$includeRoot)
    {
        $first=rtrim($resolvedPath,'/'); $pages=[];
        if ($includeRoot || $first!==$path) {
            $pages[$first]=trim((new \DOMXPath($doc))->query('//h1')->item(0)?->textContent ?? '') ?: basename($first);
        }
        foreach ($doc->getElementsByTagName('a') as $a) {
            $p=$this->path($a->getAttribute('href'),$host,$resolvedPath);
            if ($p && str_starts_with($p,$path.'/') && !str_contains($p,'?') && !str_contains($p,'#') && !$this->itemId($p,$host) && trim($a->textContent)!=='') {
                $p=rtrim($p,'/'); if (!isset($pages[$p])) $pages[$p]=trim($a->textContent);
            }
        }
        return $pages;
    }
    private function preview($host,$path,$source)
    {
        $doc = $this->document($host,$path,$resolvedPath);
        $xp = new \DOMXPath($doc);
        $root = null; $selector = '';
        foreach (['//*[@id="exhibit-blocks"]','//*[contains(concat(" ",normalize-space(@class)," ")," exhibit-blocks ")]','//*[@id="exhibit-page"]','//*[@id="exhibit"]','//*[@id="content"]','//main'] as $query) {
            $root = $xp->query($query)->item(0);
            if ($root) { $selector=$query; break; }
        }
        if (!$root) throw new \RuntimeException('No recognizable content container found; inspect source HTML.');
        $title = trim($xp->query('//h1')->item(0)?->textContent ?? $doc->title ?? '');
        $blocks = $xp->query('.//*[contains(concat(" ",normalize-space(@class)," ")," exhibit-block ")]',$root);
        $emptySource=$selector==='//*[@id="exhibit-blocks"]' && $blocks->length===0;
        if (!$emptySource && $selector==='//*[@id="exhibit-blocks"]' && $blocks->length===1) {
            $onlyBlock=$blocks->item(0);
            $substantive=$xp->query('.//text()[normalize-space(.)!=""]',$onlyBlock);
            $media=$xp->query('.//img | .//iframe | .//object | .//embed | .//video | .//audio | .//canvas | .//svg',$onlyBlock);
            $links=$xp->query('.//a[@href]',$onlyBlock);
            if ($substantive->length===0 && $media->length===0 && $links->length===0) $emptySource=true;
        }
        if ($emptySource) {
            foreach ($root->childNodes as $child) {
                if ($child instanceof \DOMElement
                    && preg_match('~(?:^|\s)exhibit-block(?:\s|$)~',(string)$child->getAttribute('class'))) {
                    continue;
                }
                if ($child instanceof \DOMElement
                    || $child instanceof \DOMText && preg_replace('/[\s\x{00a0}\x{200b}\x{feff}]+/u','',(string)$child->nodeValue)!=='') {
                    $emptySource=false;
                    break;
                }
            }
            if ($emptySource && $blocks->length===0 && $xp->query('//*[contains(concat(" ",normalize-space(@class)," ")," exhibit-block ")]')->length) {
                $emptySource=false;
            }
            $content=$xp->query('//*[@id="content"]')->item(0) ?? $xp->query('//body')->item(0);
            if ($emptySource && $content && $content!==$root) {
                $chrome='ancestor::nav or ancestor::header or ancestor::footer or ancestor::h1 or ancestor::noscript or ancestor::*[@id="exhibit-pages" or @id="exhibit-page-navigation" or @id="exhibit-page-nav" or @id="exhibit-nav-prev" or @id="exhibit-nav-next" or contains(concat(" ",normalize-space(@class)," ")," exhibit-page-nav ") or contains(concat(" ",normalize-space(@class)," ")," exhibit-page-navigation ") or contains(concat(" ",normalize-space(@class)," ")," pagination ") or contains(concat(" ",normalize-space(@class)," ")," skip-link ")]';
                $norm=static fn($v)=>mb_strtolower(preg_replace('/\s+/u',' ',trim((string)$v)));
                $pageTitles=array_filter([$norm($title),$norm(preg_split('/\s+[|\x{2013}\x{2014}-]\s+/u',(string)($xp->query('//head/title')->item(0)?->textContent))[0]??'')]);
                $isPageTitle=static fn($node)=>$node instanceof \DOMElement && $node->tagName==='h2' && in_array($norm($node->textContent),$pageTitles,true);
                $contentText=$xp->query('.//text()[not(ancestor-or-self::*[@id="exhibit-blocks"]) and not('.$chrome.')]',$content);
                foreach ($contentText as $textNode) {
                    if (preg_replace('/[\s\x{00a0}\x{200b}\x{feff}]+/u','',(string)$textNode->nodeValue)!=='') {
                        for ($p=$textNode->parentNode; $p instanceof \DOMElement && $p!==$content && !$isPageTitle($p); $p=$p->parentNode);
                        if ($p instanceof \DOMElement && $p!==$content) continue;
                        $emptySource=false;
                        break;
                    }
                }
                $contentSignals=$xp->query('.//*[self::img or self::iframe or self::video or self::audio or self::object or self::embed or self::canvas or self::svg or self::script or self::style or self::ul or self::ol or self::li or self::blockquote or self::table or self::h2 or self::h3 or self::h4 or self::h5 or self::h6][not(ancestor-or-self::*[@id="exhibit-blocks"]) and not('.$chrome.')]',$content);
                foreach ($contentSignals as $signal) {
                    if ($isPageTitle($signal)) continue;
                    if (in_array($signal->tagName,['script','style'],true) && !preg_match('/timeline|knightlab|leaflet|map|embed|iframe|player|viewer|video|audio/i',$signal->textContent.' '.$signal->getAttribute('src'))) continue;
                    $emptySource=false;
                    break;
                }
            }
        }
        $context=$this->textContext($root,$source.$resolvedPath);
        $result = ['title'=>$title,'url'=>$source.$path,'resolved_url'=>$source.$resolvedPath,'selector'=>$selector,'blocks'=>[],'embeds'=>[],'standalone_embeds'=>[],'standalone_attachments'=>[],'empty_source'=>$emptySource,'truncated'=>count($blocks)>50,'text_context'=>$context];
        $nodes = $blocks->length ? iterator_to_array($blocks) : [$root];
        $mapMarkersSeen=0;
        foreach (array_slice($nodes,0,50) as $blockIndex=>$node) {
            $b=['layout'=>$node->getAttribute('class'),'html'=>'','text'=>'','images'=>[],'external_images'=>[],'ambiguous_images'=>[],'links'=>[],'items'=>[],'attachments'=>[],'settings'=>[],'embeds'=>[],'unsupported_media'=>[]];
            $b['block_number']=$blockIndex+1;
            $b['truncated']=strlen($doc->saveHTML($node))>100000;
            $previewDoc=new \DOMDocument();
            $previewRoot=$previewDoc->appendChild($previewDoc->createElement('div'));
            $previewNode=$previewDoc->importNode($node,true);
            $previewRoot->appendChild($previewNode);
            $isMapBlock=preg_match('~(?:^|\s)layout-geolocation-map(?:\s|$)~',$b['layout'])===1;
            if ($isMapBlock) {
                try {
                    if ($mapMarkersSeen>=100) throw new MapRequestLimitException('Map page marker limit exceeded.');
                    $this->validateMapContainerStructure($node);
                    $b['map_locations']=$this->parseMapLocations($node,$host);
                    $mapMarkersSeen+=count($b['map_locations']);
                    if ($mapMarkersSeen>100) throw new MapRequestLimitException('Map page marker limit exceeded.');
                    foreach ($b['map_locations'] as $location) $b['items'][$location['item_id']]=[];
                } catch (\Throwable $e) {
                    $b['map_locations']=[];
                    $b['map_error']=$e->getMessage();
                }
                foreach (iterator_to_array($previewNode->getElementsByTagName('script')) as $script) {
                    if ($script->parentNode) $script->parentNode->removeChild($script);
                }
                $previewXp=new \DOMXPath($previewDoc);
                foreach (iterator_to_array($previewXp->query('.//*[contains(concat(" ",normalize-space(@class)," ")," geolocation-map ") or contains(concat(" ",normalize-space(@class)," ")," leaflet-container ")]',$previewNode)) as $mapContainer) {
                    if ($mapContainer->parentNode) $mapContainer->parentNode->removeChild($mapContainer);
                }
            }
            foreach ((new \DOMXPath($previewDoc))->query('.//img[@src]',$previewNode) as $img) $img->setAttribute('src',self::urlWithoutQuery($img->getAttribute('src')));
            $pageUrl=$source.$resolvedPath;
            foreach ((new \DOMXPath($previewDoc))->query('.//iframe[@src]',$previewNode) as $iframe) {
                if (self::describePdfEmbed($iframe->getAttribute('src'),$host,$pageUrl)['valid']) {
                    $iframe->parentNode->replaceChild($previewDoc->createComment('PDF attachment represented by native media'),$iframe);
                }
            }
            $previewObjects=iterator_to_array((new \DOMXPath($previewDoc))->query('.//object',$previewNode));
            foreach ($previewObjects as $object) {
                if ($object->parentNode) $object->parentNode->replaceChild($previewDoc->createComment('Object content omitted'),$object);
            }
            foreach (iterator_to_array((new \DOMXPath($previewDoc))->query('.//audio',$previewNode)) as $audio) {
                if ($audio->parentNode) $audio->parentNode->removeChild($audio);
            }
            $imageFallbacks=$this->replaceNarrativeImages($previewNode,$host,true);
            $b['external_images']=$imageFallbacks['external'];
            $b['html']=substr($previewDoc->saveHTML($previewNode),0,100000);
            $b['diagnostic_html']=self::diagnosticHtml($b['html']);
            $b['text']=trim(($isMapBlock || $previewObjects)?$previewNode->textContent:$node->textContent);
            foreach ($xp->query('.//*[contains(concat(" ",normalize-space(@class)," ")," exhibit-items ") or contains(concat(" ",normalize-space(@class)," ")," gallery ")]',$node) as $layout) {
                $b['settings'][]=$layout->getAttribute('class');
            }
            foreach ($xp->query('.//object[not(ancestor::object)] | .//embed[not(ancestor::object)] | .//video[not(ancestor::object)]',$node) as $unsupported) {
                if ($unsupported->tagName==='object'
                    && !$xp->query('ancestor::*[contains(concat(" ",normalize-space(@class)," ")," exhibit-item-caption ")]',$unsupported)->length
                    && self::describePdfObject($unsupported,$host,$pageUrl)['valid']) continue;
                $b['unsupported_media'][]=['type'=>strtolower($unsupported->tagName),'title'=>$unsupported->tagName==='object'?'Object attachment':(trim($unsupported->getAttribute('title'))?:'Untitled media')];
            }
            $mediaNodes=iterator_to_array($xp->query('.//a[@href][.//img][not(ancestor::object)] | .//iframe[not(ancestor::object) and not(ancestor::*[contains(concat(" ",normalize-space(@class)," ")," exhibit-item-caption ")])] | .//object[not(ancestor::object) and not(ancestor::*[contains(concat(" ",normalize-space(@class)," ")," exhibit-item-caption ")])] | .//audio[not(ancestor::object) and not(ancestor::*[contains(concat(" ",normalize-space(@class)," ")," exhibit-item-caption ")])]',$node));
            $mediaNodes=array_values(array_filter($mediaNodes,function($mediaNode) use ($host) {
                if (in_array(strtolower($mediaNode->nodeName),['iframe','object'],true)) return true;
                if (strtolower($mediaNode->nodeName)==='audio') return true;
                if ($this->itemId($mediaNode->getAttribute('href'),$host)!==null) return true;
                return $this->hasExhibitItemAncestor($mediaNode);
            }));
            $captions=$this->attachmentCaptions($xp,$node,$mediaNodes);
            $b['format_warnings']=[];
            foreach ($mediaNodes as $index=>$mediaNode) {
                $caption=$captions[$index];
                $captionHtml=$caption===null ? null : ($caption===false ? '' : $this->safeText($caption,$context,$b['format_warnings']));
                if ($mediaNode instanceof \DOMElement && strtolower($mediaNode->tagName)==='object') {
                    $pdf=self::describePdfObject($mediaNode,$host,$pageUrl);
                    if ($pdf['valid']) {
                        $filename=trim($mediaNode->getElementsByTagName('a')->item(0)->textContent);
                        $b['attachments'][]=['type'=>'pdf','id'=>null,'caption'=>$captionHtml,'alt'=>null,'class'=>'','src'=>$pdf['identity'],'path'=>parse_url($pdf['identity'],PHP_URL_PATH) ?: '', 'object_position_valid'=>$this->pdfObjectPositionValid($mediaNode,$node),'fallback_filename'=>self::validPdfFilename($filename)?$filename:null];
                    }
                    continue;
                }
                if ($mediaNode instanceof \DOMElement && strtolower($mediaNode->tagName)==='iframe') {
                    $pdf=self::describePdfEmbed($mediaNode->getAttribute('src'),$host,$pageUrl);
                    if ($pdf['valid']) {
                        $attachment=['type'=>'pdf','id'=>$this->mediaItemIdForNode($xp,$mediaNode,$node,$host),'caption'=>$captionHtml,'alt'=>null,'class'=>'','src'=>$pdf['source_identity'],'path'=>parse_url($pdf['source_identity'],PHP_URL_PATH) ?: ''];
                        $title=trim($mediaNode->getAttribute('title'));
                        if (!empty($pdf['viewer']) && preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i',$title)) {
                            $historical=self::describePdfSourceUrl($title);
                            $attachment['historical_source']=$historical['valid']?$historical['identity']:null;
                        } elseif (self::validPdfFilename($title)) {
                            $attachment['fallback_filename']=$title;
                            $attachment['require_pdf_url_identity']=true;
                        }
                        $b['attachments'][]=$attachment;
                    } else {
                        $embed=self::describeEmbed($mediaNode);
                        $embed['type']=$embed['provider']==='Internet Archive video'?'video':'unsupported';
                        $embed['caption_html']=$captionHtml;
                        $embed['pdf_candidate']=$pdf['candidate'];
                        if ($pdf['candidate']) {
                            $embed['pdf_stage']=$pdf['stage'];
                            $embed['reason']=$pdf['reason'];
                        }
                        $b['embeds'][]=$embed;
                    }
                    continue;
                }
                if ($mediaNode instanceof \DOMElement && strtolower($mediaNode->tagName)==='audio') {
                    $src=trim($mediaNode->getAttribute('src'));
                    $fallback=$mediaNode->getElementsByTagName('a')->item(0);
                    $filename=$fallback instanceof \DOMElement ? trim($fallback->textContent) : '';
                    $b['attachments'][]=[
                        'type'=>'audio',
                        'id'=>$this->mediaItemIdForNode($xp,$mediaNode,$node,$host),
                        'caption'=>$captionHtml,
                        'alt'=>null,
                        'class'=>$mediaNode->getAttribute('class'),
                        'src'=>$src,
                        'path'=>parse_url($src,PHP_URL_PATH) ?: '',
                        'fallback_filename'=>self::validAudioFilename($filename)?$filename:null,
                    ];
                    continue;
                }
                $id=$this->itemId($mediaNode->getAttribute('href'),$host);
                $images=$xp->query('.//img',$mediaNode);
                foreach ($images as $img) {
                    $b['attachments'][]=['type'=>'image','id'=>$id,'caption'=>$images->length===1 ? $captionHtml : ($captionHtml==='' ? '' : null),'alt'=>$img->hasAttribute('alt')?$img->getAttribute('alt'):null,'class'=>$img->getAttribute('class'),'src'=>self::urlWithoutSignedQuery($img->getAttribute('src')),'path'=>parse_url($img->getAttribute('src'),PHP_URL_PATH) ?: ''];
                }
            }
            foreach ($b['attachments'] as &$attachment) {
                if ($attachment['caption']!==null) $attachment['diagnostic_caption']=self::diagnosticHtml($attachment['caption']);
            }
            unset($attachment);
            foreach ($xp->query('.//img[not(ancestor::object)]',$node) as $img) {
                $anchor=$img->parentNode;
                while ($anchor && !($anchor instanceof \DOMElement && strtolower($anchor->tagName)==='a')) $anchor=$anchor->parentNode;
                $itemId=$anchor instanceof \DOMElement?$this->itemId($anchor->getAttribute('href'),$host):null;
                if ($itemId!==null) {
                    $b['images'][]=['src'=>self::diagnosticUrl($img->getAttribute('src')),'alt'=>$img->getAttribute('alt'),'hasAlt'=>$img->hasAttribute('alt')];
                } elseif ($this->hasExhibitItemAncestor($img) || $this->hasSourceHostImageLink($anchor,$host)) {
                    $b['ambiguous_images'][]=['alt'=>$img->getAttribute('alt'),'src'=>self::diagnosticUrl($img->getAttribute('src'))];
                }
            }
            foreach ($xp->query('.//a[@href][not(ancestor::object)]',$node) as $a) {
                $href=$a->getAttribute('href');
                $b['links'][]=['href'=>self::diagnosticUrl($href),'label'=>trim($a->textContent)];
                if ($id=$this->itemId($href,$host)) $b['items'][$id]=[];
            }
            foreach ($b['items'] as $id=>&$matches) {
                try { $matches=$this->db->fetchAllAssociative('SELECT DISTINCT r.item_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.endpoint IN (?, ?) AND r.remote_type = ? AND r.remote_id = ?',[$source.'/api',$source.'/api/','item',$id]); }
                catch (\Throwable $e) { $matches=null; }
            }
            unset($matches);
            $result['blocks'][]=$b;
        }
        foreach ($xp->query('.//iframe[not(ancestor::object) and not(ancestor::*[contains(concat(" ",normalize-space(@class)," ")," exhibit-item-caption ")])]', $root) as $iframe) {
            $pageUrl=$source.$resolvedPath;
            $pdf=self::describePdfEmbed($iframe->getAttribute('src'),$host,$pageUrl);
            if ($pdf['valid']) {
                if ($blocks->length) {
                    $insideBlock=false;
                    for ($ancestor=$iframe->parentNode; $ancestor instanceof \DOMElement && $ancestor!==$root; $ancestor=$ancestor->parentNode) {
                        if (preg_match('~(?:^|\s)exhibit-block(?:\s|$)~',$ancestor->getAttribute('class'))) { $insideBlock=true; break; }
                    }
                    if (!$insideBlock) $result['standalone_attachments'][]=['type'=>'pdf','title'=>'PDF document','reason'=>'PDF viewer is outside a recognized source block; item and caption association cannot be verified.'];
                }
                continue;
            }
            $embed=self::describeEmbed($iframe);
            $embed['type']=$embed['provider']==='Internet Archive video'?'video':'unsupported';
            $embed['pdf_candidate']=$pdf['candidate'];
            if ($pdf['candidate']) {
                $embed['pdf_stage']=$pdf['stage'];
                $embed['reason']=$pdf['reason'];
            }
            $result['embeds'][]=$embed;
            if ($blocks->length) {
                $insideBlock=false;
                for ($ancestor=$iframe->parentNode; $ancestor instanceof \DOMElement && $ancestor!==$root; $ancestor=$ancestor->parentNode) {
                    if (preg_match('~(?:^|\s)exhibit-block(?:\s|$)~',$ancestor->getAttribute('class'))) { $insideBlock=true; break; }
                }
                if (!$insideBlock) $result['standalone_embeds'][]=$embed;
            }
        }
        if ($blocks->length) {
            foreach ($xp->query('.//object[not(ancestor::*[contains(concat(" ",normalize-space(@class)," ")," exhibit-block ")])]',$root) as $object) {
                $result['standalone_attachments'][]=['type'=>'object','title'=>'Object attachment','reason'=>'Object is outside a recognized source block; its content and caption cannot be verified.'];
            }
        }
        return $result;
    }
    private static function describePdfObject(\DOMElement $object,$host,$pageUrl): array
    {
        $invalid=['valid'=>false];
        if (strtolower(trim($object->getAttribute('type')))!=='application/pdf' || !$object->hasAttribute('data')) return $invalid;
        $data=$object->getAttribute('data');
        $anchor=null;
        foreach ($object->childNodes as $child) {
            if ($child instanceof \DOMText && trim($child->nodeValue)==='') continue;
            if (!$child instanceof \DOMElement || strtolower($child->tagName)!=='a' || $anchor!==null || !$child->hasAttribute('href') || $child->getAttribute('href')!==$data) return $invalid;
            foreach ($child->childNodes as $content) if (!$content instanceof \DOMText) return $invalid;
            $anchor=$child;
        }
        if (!$anchor) return $invalid;
        return self::describePdfReference($data,$host,$pageUrl);
    }
    private function pdfObjectPositionValid(\DOMNode $object,\DOMNode $block): bool
    {
        $parent=$object->parentNode;
        if (!$parent instanceof \DOMElement || !preg_match('~(?:^|\s)exhibit-items(?:\s|$)~',$parent->getAttribute('class'))) return false;
        for ($current=$object; $current && $current!==$block; $current=$current->parentNode) {
            for ($previous=$current->previousSibling; $previous; $previous=$previous->previousSibling) {
                if ($previous instanceof \DOMElement || $previous instanceof \DOMText && trim($previous->nodeValue)!=='') return false;
            }
        }
        return $current===$block;
    }
    public static function validateEmbedUrl($url)
    {
        $result=['supported'=>false,'valid'=>false,'provider'=>'Unsupported external embed','reason'=>'Provider is not approved.','url'=>null];
        if (!is_string($url) || $url==='' || strlen($url)>4096 || preg_match('~[\x00-\x20\x7f\\\\]~',$url) || preg_match('~%(?![0-9a-fA-F]{2})~',$url)) {
            $result['reason']='Embed URL is malformed or unsafe.';
            return $result;
        }
        $parts=parse_url($url);
        if ($parts===false || strtolower($parts['scheme']??'')!=='https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])) {
            $result['reason']='Only credential-free HTTPS embed URLs without ports or fragments are accepted.';
            return $result;
        }
        $provider=self::embedProviderRegistry()[strtolower($parts['host']??'')]??null;
        if (!$provider) return $result;
        $result['provider']=$provider['name'];
        $result['reason']=$provider['name'].' URL does not use the approved embed path or configuration.';
        if (isset($provider['path_pattern']) ? preg_match($provider['path_pattern'],$parts['path']??'')!==1 : ($parts['path']??'')!==$provider['path']) {
            $result['reason']=$provider['name'].' URL does not use the approved embed path.';
            return $result;
        }
        $allowed=array_fill_keys(array_keys($provider['parameters']),true);
        $values=[];
        if (($parts['query']??'')!=='') {
            foreach (explode('&',$parts['query']) as $pair) {
                if ($pair==='' || !str_contains($pair,'=')) return $result;
                [$key,$value]=explode('=',$pair,2);
                $key=rawurldecode($key); $value=rawurldecode(str_replace('+','%20',$value));
                if (preg_match('~(?:^|_)(?:signature|sig|token|key|auth|access_token|expires|credential|policy)(?:$|_)|^x-amz-~i',$key)) {
                    $result['reason']='Temporary signing credentials are not accepted.';
                    return $result;
                }
                if (!isset($allowed[$key]) || array_key_exists($key,$values) || preg_match('~[\x00-\x20\x7f]~',$value)) {
                    $result['reason']='An unapproved or duplicate configuration parameter was found.';
                    return $result;
                }
                $values[$key]=$value;
            }
        }
        foreach ($provider['required'] as $required) if (!isset($values[$required])) return $result;
        foreach ($values as $key=>$value) {
            $valid=match ($provider['parameters'][$key]) {
                'timeline_source'=>self::validTimelineSource($value),
                'token'=>preg_match('~^[A-Za-z0-9_-]{1,64}$~D',$value)===1,
                'language'=>preg_match('~^[A-Za-z]{2,3}(?:-[A-Za-z]{2,4})?$~D',$value)===1,
                'zoom'=>ctype_digit($value) && (int)$value>=1 && (int)$value<=10,
                'height'=>ctype_digit($value) && (int)$value>=100 && (int)$value<=1200,
                default=>false,
            };
            if (!$valid) return $result;
        }
        $result['supported']=true;
        $result['valid']=true;
        $result['reason']='Validated '.$provider['name'].' configuration; migration will use an accessible link fallback.';
        $result['url']=$url;
        return $result;
    }
    private static function describePdfViewer($url,$host,$baseUrl=null)
    {
        $result=['valid'=>false,'file_url'=>null,'reason'=>'Unsupported PDF viewer URL.','stage'=>'viewer URL validation'];
        $viewerUrl=self::resolveHttpsReference($url,$host,$baseUrl);
        if ($viewerUrl===null) {
            $result['reason']='PDF viewer URL could not be safely resolved as HTTPS.';
            return $result;
        }
        $viewer=parse_url($viewerUrl);
        $allowedPaths=[
            '/plugins/PdfEmbed/pdf-embed-js/web/viewer.html',
            '/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html',
        ];
        if ($viewer===false || strtolower($viewer['scheme']??'')!=='https' || strtolower($viewer['host']??'')!==strtolower($host)
            || isset($viewer['user']) || isset($viewer['pass']) || isset($viewer['port'])
            || (isset($viewer['fragment']) && !preg_match('~^locale=[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})?$~D',$viewer['fragment']))
            || !in_array($viewer['path']??'',$allowedPaths,true)) {
            $result['reason']='PDF viewer host or path is not approved.';
            return $result;
        }
        $file=null;
        foreach (explode('&',$viewer['query']??'') as $pair) {
            if ($pair==='' || !str_contains($pair,'=')) {
                $result['reason']='PDF viewer configuration is malformed.';
                return $result;
            }
            [$key,$value]=explode('=',$pair,2);
            if (rawurldecode($key)!=='file' || $file!==null) {
                $result['reason']='PDF viewer must contain exactly one file parameter and no other query parameters.';
                return $result;
            }
            $file=rawurldecode($value);
        }
        if (!is_string($file) || $file==='' || strlen($file)>4096 || preg_match('~[\x00-\x20\x7f\\\\]~',$file) || preg_match('~%(?![0-9a-fA-F]{2})~',$file)) {
            $result['reason']='PDF viewer file parameter is malformed or unsafe.';
            return $result;
        }
        $fileParts=parse_url($file);
        if ($fileParts===false || strtolower($fileParts['scheme']??'')!=='https' || !isset($fileParts['host'])) {
            $result['reason']='PDF viewer file parameter must contain an absolute HTTPS URL.';
            $result['stage']='PDF viewer file parameter';
            return $result;
        }
        $source=self::describePdfReference($file,$host,$viewerUrl);
        if (!$source['valid']) {
            $result['reason']='PDF viewer file parameter failed '.$source['stage'].': '.$source['reason'];
            $result['stage']='PDF viewer file parameter';
            return $result;
        }
        return ['valid'=>true,'file_url'=>$source['url'],'source_identity'=>$source['identity'],'reason'=>'Validated Classic PdfEmbed viewer; the viewer itself will not be migrated.','stage'=>'validated','viewer'=>true];
    }
    private static function describePdfEmbed($url,$host,$baseUrl=null)
    {
        $candidate=self::isPdfCandidate($url);
        $viewerUrl=self::resolveHttpsReference($url,$host,$baseUrl);
        $viewerParts=$viewerUrl===null?false:parse_url($viewerUrl);
        $viewerPaths=[
            '/plugins/PdfEmbed/pdf-embed-js/web/viewer.html',
            '/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html',
        ];
        if ($viewerParts!==false && in_array($viewerParts['path']??'',$viewerPaths,true)) {
            $viewer=self::describePdfViewer($url,$host,$baseUrl);
            $viewer['candidate']=true;
            return $viewer;
        }
        if (!$candidate) return ['valid'=>false,'candidate'=>false,'stage'=>'classification','reason'=>'Not a recognized PDF attachment.'];
        $source=self::describePdfReference($url,$host,$baseUrl);
        $source['candidate']=true;
        if ($source['valid']) {
            $source['file_url']=$source['url'];
            $source['source_identity']=$source['identity'];
            $source['reason']='Validated HTTPS PDF source; no remote request will be made.';
        }
        return $source;
    }
    private static function isPdfCandidate($url)
    {
        if (!is_string($url) || $url==='' || strlen($url)>8192) return false;
        $parts=parse_url($url);
        if ($parts===false) return false;
        $path=(string)($parts['path']??'');
        return preg_match('~\.pdf$~iD',rawurldecode($path))===1
            || preg_match('~/plugins/PdfEmbed/(?:pdf-embed-js/|views/shared/pdf-embed-js/)web/viewer\.html$~iD',$path)===1;
    }
    private static function resolveHttpsReference($url,$host,$baseUrl=null)
    {
        if (!is_string($url) || $url==='' || strlen($url)>8192 || preg_match('~[\x00-\x20\x7f\\\\]~',$url) || preg_match('~%(?![0-9a-fA-F]{2})~',$url)) return null;
        if (str_starts_with($url,'//')) return 'https:'.$url;
        $parts=parse_url($url);
        if ($parts===false) return null;
        if (isset($parts['scheme'])) return strtolower($parts['scheme'])==='https'?$url:null;
        if (isset($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return null;
        if (!is_string($host) || !preg_match('~^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$~iD',$host) || str_contains($host,'..')) return null;
        $path=(string)($parts['path']??'');
        if ($path==='' || preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$path) || preg_match('~%(?:2f|5c|25(?:2e|2f|5c))~i',$path)) return null;
        if (str_starts_with($url,'/')) return 'https://'.strtolower($host).$url;
        if ($baseUrl===null || !str_starts_with(strtolower($baseUrl),'https://')) return null;
        $base=parse_url($baseUrl);
        if ($base===false || strtolower($base['host']??'')!==strtolower($host) || isset($base['user']) || isset($base['pass']) || isset($base['port'])) return null;
        $directory=rtrim(dirname((string)($base['path']??'/')),'/.');
        return 'https://'.strtolower($host).$directory.'/'.$url;
    }
    private static function describePdfReference($url,$host,$baseUrl=null)
    {
        $result=['valid'=>false,'url'=>null,'identity'=>null,'reason'=>'PDF URL could not be safely resolved.','stage'=>'URL normalization'];
        $resolved=self::resolveHttpsReference($url,$host,$baseUrl);
        if ($resolved===null) {
            $unresolvedParts=is_string($url)?parse_url($url):false;
            if ($unresolvedParts!==false && isset($unresolvedParts['port'])) {
                $result['reason']='Explicit ports are not accepted in PDF source URLs.';
            } elseif ($unresolvedParts!==false && (isset($unresolvedParts['user']) || isset($unresolvedParts['pass']))) {
                $result['reason']='Credentials are not accepted in PDF source URLs.';
            } elseif ($unresolvedParts!==false && isset($unresolvedParts['scheme']) && strtolower($unresolvedParts['scheme'])!=='https') {
                $result['reason']='Only HTTPS PDF source URLs are accepted.';
            } elseif (is_string($url) && preg_match('~[\x00-\x20\x7f\\\\]~',$url)) {
                $result['reason']='Control characters or backslashes are not accepted in PDF source URLs.';
            } elseif (is_string($url) && preg_match('~%(?![0-9a-fA-F]{2})~',$url)) {
                $result['reason']='Malformed percent encoding in PDF source URL.';
            }
            return $result;
        }
        $parts=parse_url($resolved);
        if ($parts===false) return $result;
        if (isset($parts['user']) || isset($parts['pass'])) {
            $result['reason']='Credentials are not accepted in PDF source URLs.';
            $result['stage']='PDF source validation';
            return $result;
        }
        if (isset($parts['fragment'])) {
            if (!preg_match('~^(?:page=[0-9]{1,6}|zoom=(?:auto|page-fit|page-width|[0-9]{1,3}(?:\.[0-9]{1,2})?))$~iD',$parts['fragment'])) {
                $result['reason']='Only standard PDF page or zoom fragments are accepted.';
                $result['stage']='fragment validation';
                return $result;
            }
            unset($parts['fragment']);
            $resolved=self::buildUrl($parts);
        }
        $source=self::describePdfSourceUrl($resolved);
        if (!$source['valid']) {
            $result['reason']=$source['reason'];
            $result['stage']='PDF source validation';
            return $result;
        }
        return ['valid'=>true,'url'=>$source['url'],'identity'=>$source['identity'],'reason'=>$source['reason'],'stage'=>'validated'];
    }
    private static function buildUrl(array $parts)
    {
        $url=strtolower((string)($parts['scheme']??'https')).'://'.strtolower((string)($parts['host']??''));
        if (isset($parts['port'])) $url.=':'.$parts['port'];
        $url.=(string)($parts['path']??'/');
        if (isset($parts['query'])) $url.='?'.$parts['query'];
        return $url;
    }
    private static function describePdfSourceUrl($url)
    {
        $result=['valid'=>false,'url'=>null,'identity'=>null,'reason'=>'Unsupported PDF source URL.','stage'=>'PDF source validation'];
        if (!is_string($url) || $url==='' || strlen($url)>8192 || preg_match('~[\x00-\x20\x7f\\\\]~',$url) || preg_match('~%(?![0-9a-fA-F]{2})~',$url)) {
            $result['reason']='PDF source contains malformed encoding or unsafe characters.';
            return $result;
        }
        $parts=parse_url($url);
        if ($parts===false) {
            $result['reason']='PDF source URL could not be parsed.';
            return $result;
        }
        if (strtolower($parts['scheme']??'')!=='https' || !isset($parts['host'])) {
            $result['reason']='PDF source must resolve to an absolute HTTPS URL.';
            return $result;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            $result['reason']='Credentials are not accepted in PDF source URLs.';
            return $result;
        }
        if (isset($parts['port'])) {
            $result['reason']='Explicit ports are not accepted in PDF source URLs.';
            return $result;
        }
        if (isset($parts['fragment'])) {
            $result['reason']='PDF source fragment was not normalized before validation.';
            return $result;
        }
        if (!preg_match('~^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$~iD',$parts['host'])
            || str_contains($parts['host'],'..')
            || preg_match('~%(?:2f|5c|25(?:2e|2f|5c))~i',$parts['path']??'')) {
            $result['reason']='PDF source hostname or path encoding is not accepted.';
            return $result;
        }
        $decodedPath=rawurldecode($parts['path']??'');
        if (!preg_match('~\.pdf$~iD',$decodedPath)
            || preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$decodedPath)
            || preg_match('~(?:^|/)(?:%2e){1,2}(?:/|$)~i',$decodedPath)) {
            $result['reason']='PDF source path must end in .pdf and cannot contain traversal segments.';
            return $result;
        }
        $identity=self::mediaUrlIdentity($url,'');
        if ($identity===null || !str_starts_with($identity,'https://')) {
            $result['reason']='PDF source URL could not be normalized safely.';
            return $result;
        }
        return ['valid'=>true,'url'=>self::urlWithoutQuery($url),'identity'=>$identity,'reason'=>'Validated HTTPS PDF source; no remote request will be made.','stage'=>'validated'];
    }
    private static function validTimelineSource($source)
    {
        if (preg_match('~^[A-Za-z0-9_-]{10,200}$~D',$source)) return true;
        if (strlen($source)>2048 || preg_match('~[\x00-\x20\x7f\\\\]~',$source) || preg_match('~%(?![0-9a-fA-F]{2})~',$source)) return false;
        $parts=parse_url($source);
        if ($parts===false || strtolower($parts['scheme']??'')!=='https' || strtolower($parts['host']??'')!=='docs.google.com'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])
            || !preg_match('~^/spreadsheets/d/[A-Za-z0-9_-]{10,200}/(?:pubhtml|edit)?$~D',$parts['path']??'')) return false;
        $allowed=['gid'=>'~^[0-9]{1,12}$~D','single'=>'~^true$~D','output'=>'~^html$~D','usp'=>'~^sharing$~D'];
        $seen=[];
        if (($parts['query']??'')!=='') {
            foreach (explode('&',$parts['query']) as $pair) {
                if ($pair==='' || !str_contains($pair,'=')) return false;
                [$key,$value]=explode('=',$pair,2);
                if (!isset($allowed[$key]) || isset($seen[$key]) || !preg_match($allowed[$key],$value)) return false;
                $seen[$key]=true;
            }
        }
        return true;
    }
    private static function embedProviderRegistry()
    {
        return [
            'cdn.knightlab.com'=>[
                'name'=>'Knight Lab TimelineJS',
                'path'=>'/libs/timeline3/latest/embed/index.html',
                'required'=>['source'],
                'parameters'=>[
                    'source'=>'timeline_source',
                    'font'=>'token',
                    'lang'=>'language',
                    'initial_zoom'=>'zoom',
                    'height'=>'height',
                ],
            ],
            'archive.org'=>[
                'name'=>'Internet Archive video',
                'path_pattern'=>'~^/embed/[A-Za-z0-9][A-Za-z0-9._-]{0,255}$~D',
                'required'=>[],
                'parameters'=>[],
            ],
        ];
    }
    private static function describeEmbed(\DOMElement $iframe)
    {
        $src=$iframe->getAttribute('src');
        $result=self::validateEmbedUrl($src);
        $result['source_hash']=hash('sha256',$src);
        $result['fingerprint_source_hash']=hash('sha256',$result['valid']?$src:self::unsupportedEmbedFingerprintSource($src));
        $title=trim(preg_replace('~[\x00-\x1f\x7f]+~',' ',strip_tags($iframe->getAttribute('title'))));
        $result['title']=$title!==''?substr($title,0,160):match($result['provider']) {
            'Knight Lab TimelineJS'=>'TimelineJS interactive timeline',
            'Internet Archive video'=>'Internet Archive video',
            default=>'External interactive content',
        };
        return $result;
    }
    private static function unsupportedEmbedFingerprintSource(string $src): string
    {
        $parts=parse_url($src);
        if ($parts===false || strtolower($parts['scheme']??'')!=='https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || !isset($parts['query'])
            || preg_match('~[\x00-\x20\x7f\\\\]~',$src) || preg_match('~%(?![0-9a-fA-F]{2})~',$src)) return $src;
        $pairs=explode('&',$parts['query']);
        $keys=array_map(static fn($pair)=>strtolower(rawurldecode(explode('=',$pair,2)[0])),$pairs);
        $signatures=['signature','x-amz-signature','x-goog-signature'];
        if (!array_intersect($keys,$signatures)) return $src;
        $signingKeys=['signature','expires','policy','key-pair-id','awsaccesskeyid','googleaccessid',
            'x-amz-signature','x-amz-algorithm','x-amz-credential','x-amz-date','x-amz-expires','x-amz-signedheaders','x-amz-security-token',
            'x-goog-signature','x-goog-algorithm','x-goog-credential','x-goog-date','x-goog-expires','x-goog-signedheaders'];
        $remaining=[];
        foreach ($pairs as $i=>$pair) if (!in_array($keys[$i],$signingKeys,true)) $remaining[]=$pair;
        $queryPos=strpos($src,'?');
        return substr($src,0,$queryPos).($remaining?'?'.implode('&',$remaining):'').(isset($parts['fragment'])?'#'.$parts['fragment']:'');
    }
    private function iframeFallback(\DOMElement $iframe,array $details=[])
    {
        $fallbackDoc=new \DOMDocument();
        $fallbackDoc->loadHTML('<?xml encoding="UTF-8">'.$this->embedFallbackHtml(array_merge(self::describeEmbed($iframe),$details)),LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
        $fragment=$iframe->ownerDocument->createDocumentFragment();
        foreach ($fallbackDoc->getElementsByTagName('body')->item(0)->childNodes as $child) $fragment->appendChild($iframe->ownerDocument->importNode($child,true));
        return $fragment;
    }
    private function embedFallbackHtml(array $embed)
    {
        $provider=htmlspecialchars($embed['provider'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        if ($embed['valid']) {
            $url=htmlspecialchars($embed['url'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            $title=htmlspecialchars($embed['title'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            $description=$embed['provider']==='Internet Archive video'?'Internet Archive video':$provider.' interactive content';
            $html='<p>'.$description.' is not embedded in this Omeka S page. <a href="'.$url.'">Open '.$title.'</a></p>';
            return $html.(($embed['caption_html']??null)!==null && $embed['caption_html']!==''?'<div>'.$embed['caption_html'].'</div>':'');
        }
        $reason=htmlspecialchars($embed['reason'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $html='<p>External embedded content was not imported: '.$reason.' Review the original page.</p>';
        return $html.(($embed['caption_html']??null)!==null && $embed['caption_html']!==''?'<div>'.$embed['caption_html'].'</div>':'');
    }
    private function validExhibit($path)
    {
        if (!preg_match('~^/exhibits/show/[A-Za-z0-9_%.-]+$~D',$path) || preg_match('~(?:^|/)(?:\.|\.\.)(?:/|$)~',$path)) throw new \RuntimeException('Select an exhibition root.');
        return $path;
    }
    private function validPage($path)
    {
        if (!preg_match('~^/exhibits/show/[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)+/?$~D',$path) || $this->itemId($path,'')) throw new \RuntimeException('Select an individual exhibition page.');
        return $path;
    }
    private function plan($preview,$equivalentMediaChoices=[])
    {
        if (!is_array($equivalentMediaChoices)) throw new \RuntimeException('Equivalent media selections are invalid; run preflight again.');
        foreach ($equivalentMediaChoices as $choiceIndex=>$_) {
            if (!ctype_digit((string)$choiceIndex)) throw new \RuntimeException('Equivalent media selections are invalid; run preflight again.');
        }
        $this->lastMediaResolutions=[];
        $this->lastMapResolutions=[];
        $this->imageChecksumCache=[];
        if (!empty($preview['standalone_attachments'])) throw new \RuntimeException('An object or PDF attachment is outside a recognized content block; its item and caption cannot be resolved safely.');
        $sourcePath=parse_url($preview['url'],PHP_URL_PATH);
        $path=preg_match('~^/exhibits/show/[A-Za-z0-9_%.-]+$~D',(string)$sourcePath)
            ? $this->validExhibit($sourcePath)
            : $this->validPage($sourcePath);
        $host=strtolower((string)parse_url($preview['url'],PHP_URL_HOST));
        $sourceRoot=strtolower((string)parse_url($preview['url'],PHP_URL_SCHEME)).'://'.$host;
        if (!preg_match('~^[a-z0-9][a-z0-9-]*\.omeka\.net$~D',$host)) throw new \RuntimeException('Invalid source host for media resolution.');
        if ($preview['truncated'] || $preview['selector'] !== '//*[@id="exhibit-blocks"]' || !$preview['title']) throw new \RuntimeException('Unsupported or incomplete content container.');
        $grid = ['grid_columns'=>'12','template_name'=>'','grid_column_gap'=>'10','grid_row_gap'=>'10'];
        $blocks=[$this->gridBlock(['o:layout'=>'pageTitle','o:data'=>[]],12)]; $warnings=[]; $mediaResolutions=[]; $mapResolutions=[]; $requiresMapReview=false; $requiresEquivalentMediaReview=false; $substantiveContent=false; $usedEquivalentChoices=[];
        $strictImages=(bool)array_filter($preview['blocks'],fn($block)=>preg_match('~(?:^|\s)layout-geolocation-map(?:\s|$)~',(string)$block['layout']));
        if ($strictImages) {
            $this->mapRequestBudgetActive=true;
            if ($this->mapDeadline===null) $this->mapDeadline=microtime(true)+120;
        }
        $context=$preview['text_context']??['ids'=>[],'base'=>$preview['resolved_url']];
        $slug='eei-'.strtolower(preg_replace('~[^a-zA-Z0-9-]+~','-',basename(rtrim($path,'/'))));
        $slug=substr($slug,0,100);
        if (!empty($preview['empty_source'])) {
            $warnings[]='The source exhibit-blocks container is structurally empty. Creating this page will preserve only its title and requires explicit administrator approval.';
            return ['blocks'=>$blocks,'layout_data'=>$grid,'slug'=>$slug,'warnings'=>$warnings,'media_resolutions'=>[],'map_resolutions'=>[],'requires_embed_review'=>false,'requires_empty_page_review'=>true,'requires_equivalent_media_review'=>false,'fingerprint'=>hash('sha256',json_encode([$preview['url'],$preview['resolved_url'],$preview['title'],$grid,$blocks,$warnings,true],JSON_THROW_ON_ERROR))];
        }
        foreach ($preview['blocks'] as $blockIndex=>$b) {
            try {
            if ($b['truncated']) throw new \RuntimeException('Source block exceeds the supported size limit.');
            if (!preg_match('~\b(layout-file-text|layout-file|layout-gallery|layout-text|layout-geolocation-map)\b~',$b['layout'],$layout)) {
                throw new \RuntimeException('Unsupported source layout; inspect this block and preserve any interactive content manually before importing.');
            }
            $isMapLayout=$layout[1]==='layout-geolocation-map';
            if ($isMapLayout) {
                $requiresMapReview=true;
                if (isset($b['map_error'])) throw new \RuntimeException('Interactive map data could not be validated: '.$b['map_error']);
                if (empty($b['map_locations'])) {
                    $warnings[]=$this->blockDiagnostic($blockIndex+1,$b,'Interactive map has no validated locations; no map content was generated. Review the original map.');
                }
            }
            if (!empty($b['unsupported_media'])) throw new \RuntimeException('Unsupported '.strtoupper($b['unsupported_media'][0]['type']).' attachment detected; review the original page because this content cannot be migrated safely.');
            foreach ($b['attachments'] as $attachment) {
                if (array_key_exists('object_position_valid',$attachment)
                    && (!$attachment['object_position_valid'] || $layout[1]!=='layout-file-text' || !empty($b['embeds']))) {
                    throw new \RuntimeException('PDF object layout or content order cannot be preserved safely.');
                }
            }
            if ($isMapLayout && ($b['attachments'] || !empty($b['embeds']))) throw new \RuntimeException('Attachments or embedded media outside map markers in a map block are unsupported.');
            if (!empty($b['ambiguous_images'])) throw new \RuntimeException('An image inside an archival item container or same-source link has no verified item association.');
            if (!empty($b['external_images'])) $warnings[]=$this->blockDiagnostic($blockIndex+1,$b,'External narrative images were not downloaded and are represented by accessible disclosures; review the original page.');
            foreach ($b['embeds']??[] as $embed) {
                if (!empty($embed['pdf_candidate'])) {
                    throw new \RuntimeException('Direct PDF recognition failed at '.$embed['pdf_stage'].': '.$embed['reason']);
                }
            }
            $hasSourceText=preg_replace('/[\s\x{00a0}\x{200b}\x{feff}]+/u','',(string)$b['text'])!=='';
            $hasReferenceMarkup=preg_match('~\b(?:id|name)\s*=\s*["\']~i',$b['html'])===1;
            if (!$hasSourceText && !$b['attachments'] && !$b['images'] && empty($b['embeds']) && empty($b['map_locations']) && !$hasReferenceMarkup) {
                $warnings[]=$this->blockDiagnostic($blockIndex+1,$b,'Empty source block was omitted; no narrative or attachments were detected.');
                continue;
            }
            $mapBlock=null; $mapListBlock=null; $mapMediaBlock=null;
            if ($isMapLayout) {
                $mapMarkers=[]; $mapAttachments=[];
                $this->mapMarkersProcessed+=count($b['map_locations']);
                if ($this->mapMarkersProcessed>100) throw new MapRequestLimitException('Map operation marker limit exceeded.');
                foreach ($b['map_locations'] as $location) {
                    $this->checkMapDeadline();
                    $matches=$b['items'][$location['item_id']]??[];
                    if ($matches===null) throw new \RuntimeException('Map marker original item '.$location['item_id'].' mapping lookup failed.');
                    if (count($matches)!==1) {
                        $status=$matches?'ambiguous':'missing';
                        throw new \RuntimeException('Map marker original item '.$location['item_id'].' has '.$status.' source-specific item mapping.');
                    }
                    $item=$this->api->read('items',(int)$matches[0]['item_id'])->getContent();
                    if ((int)$item->id()!==(int)$matches[0]['item_id']) {
                        throw new \RuntimeException('Map marker original item '.$location['item_id'].' resolved to a different local item; mapping ownership could not be verified.');
                    }
                    $resolvedMedia=$this->resolveMapMedia($host,$location['item_id'],$location['src'],$item);
                    $media=$resolvedMedia['media'];
                    $caption=$this->validatedMapCaption($location['caption']);
                    $mapMarkers[]=[
                        'title'=>$location['title'],
                        'latitude'=>$location['lat'],
                        'longitude'=>$location['lng'],
                        'caption'=>$caption,
                        'media_type'=>$resolvedMedia['type']??'image',
                        'document_url'=>$resolvedMedia['document_url']??null,
                    ];
                    $number=count($mapMarkers);
                    $attachmentCaption='<p>'.$number.'. '.htmlspecialchars($location['title'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p>';
                    if (($resolvedMedia['type']??'image')==='pdf') {
                        $attachmentCaption.='<p>Verified archival document.</p>';
                    } elseif ($location['alt']!=='') {
                        $attachmentCaption.='<p>Image description: '.htmlspecialchars($location['alt'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p>';
                    }
                    $mapAttachments[]=['o:item'=>['o:id'=>(int)$item->id()],'o:media'=>['o:id'=>(int)$media->id()],'o:caption'=>$this->validatedMapCaption($attachmentCaption.$caption)];
                    $mapResolutions[]=['type'=>$resolvedMedia['type']??'image','remote_item_id'=>$location['item_id'],'remote_file_id'=>$resolvedMedia['remote_file_id'],'local_item_id'=>(int)$item->id(),'media_id'=>(int)$media->id(),'title'=>$location['title'],'latitude'=>$location['lat'],'longitude'=>$location['lng'],'method'=>$resolvedMedia['method']];
                    if (isset($resolvedMedia['evidence_fingerprint'])) $mapResolutions[count($mapResolutions)-1]['evidence_fingerprint']=$resolvedMedia['evidence_fingerprint'];
                    $this->lastMapResolutions=$mapResolutions;
                }
                if (!empty($b['map_locations'])) {
                    $mappingAvailable=$this->mappingAvailable();
                    if ($mappingAvailable) $mapBlock=$this->nativeMapBlock($mapMarkers);
                    $mapListBlock=['o:layout'=>'html','o:data'=>['html'=>$this->mapLocationList($mapMarkers,$mappingAvailable)]];
                    $mapMediaBlock=['o:layout'=>'media','o:data'=>['layout'=>'','media_display'=>'thumbnail','thumbnail_type'=>'square','show_title_option'=>'item_title'],'o:attachment'=>$mapAttachments];
                    $warnings[]=$mappingAvailable
                        ? 'Map block '.($blockIndex+1).' uses Mapping 2.4.1 and its configured basemap. Popups contain text only; verified media, links and captions are in the accompanying location list and media block.'
                        : 'Mapping 2.4.1 is unavailable or unsupported. Map block '.($blockIndex+1).' will be imported as a static location list and verified media without interactivity.';
                    $warnings[]='Map locations with the same coordinates may overlap. The ordered location list and verified media remain available if tiles or Mapping are unavailable.';
                    if ($mappingAvailable) $warnings[]="Mapping's fit-all-features control does not include these overlay locations. The initial view is fitted to their bounds.";
                    $warnings[]="If selected local map media are later removed, Omeka may display an item's primary media instead; review attachments after media changes.";
                }
            }
            $imageAttachments=array_filter($b['attachments'],fn($attachment)=>($attachment['type']??'image')==='image');
            $supportedExternalMedia=array_filter($b['embeds']??[],fn($embed)=>$embed['valid']);
            if (count($b['images'])!==count($imageAttachments)) {
                throw new \RuntimeException('Image attachment count mismatch: detected '.count($b['images']).' image element(s), but extracted '.count($imageAttachments).' image attachment(s).');
            }
            $attachments=[];
            foreach ($b['attachments'] as $attachmentIndex=>$a) {
                if ($a['caption']===null) throw new \RuntimeException('Ambiguous caption for '.$a['type'].' attachment'.($a['id']!==null?' on original item '.$a['id']:'').'.');
                $selectedEquivalentMediaId=null;
                if (array_key_exists($attachmentIndex,$equivalentMediaChoices)) {
                    $choice=$equivalentMediaChoices[$attachmentIndex];
                    if ((!is_int($choice) && !is_string($choice)) || !ctype_digit((string)$choice) || (int)$choice<1) {
                        throw new \RuntimeException('Equivalent media selection is invalid; run preflight again.');
                    }
                    $selectedEquivalentMediaId=(int)$choice;
                }
                if (($a['type']??'image')==='pdf' && array_key_exists('historical_source',$a) && $a['historical_source']===null) {
                    throw new \RuntimeException('PDF viewer title contains an invalid historical source URL.');
                }
                if (($a['type']??'image')==='audio') {
                    $resolution=$this->resolveAudioBySource($host,$a['src']??'',$sourceRoot,$a['fallback_filename']??null);
                    $item=$resolution['item'];
                    $remoteItemId=$resolution['remote_item_id'];
                } elseif (($a['type']??'image')==='pdf' && ($a['id']===null || isset($a['historical_source']))) {
                    $resolution=$this->resolvePdfBySource($host,$a['historical_source']??$a['src']??'',$sourceRoot,isset($a['historical_source'])?$a['src']:null,$a['id'],$a['fallback_filename']??null,$a['require_pdf_url_identity']??false);
                    $item=$resolution['item'];
                    $remoteItemId=$resolution['remote_item_id'];
                } else {
                    if ($a['id']===null) throw new \RuntimeException('No unique original item link is associated with the '.strtoupper($a['type']).' attachment.');
                    $matches=$b['items'][$a['id']] ?? [];
                    if (count($matches)!==1) throw new \RuntimeException('Missing or ambiguous mapping for original item '.($a['id'] ?? 'unknown').'.');
                    $item=$this->api->read('items',(int)$matches[0]['item_id'])->getContent();
                    if ((int)$item->id()!==(int)$matches[0]['item_id']) throw new \RuntimeException('Local item mapping did not resolve to the expected item.');
                    $remoteItemId=(int)$a['id'];
                    $resolution=($a['type']??'image')==='pdf'
                        ? $this->resolvePdfMedia($host,$remoteItemId,$a['src']??'',$item)
                        : ($strictImages
                            ? $this->resolveMapMedia($host,$remoteItemId,$a['src']??'',$item,'image')
                            : $this->resolveMedia($host,$remoteItemId,$a['src']??'',$item,$selectedEquivalentMediaId,$attachmentIndex));
                }
                if ($selectedEquivalentMediaId!==null && empty($resolution['equivalent_selection'])) {
                    throw new \RuntimeException('Equivalent media selection is no longer applicable; run preflight again.');
                }
                $media=$resolution['media'];
                $resolvedType=$resolution['type']??($a['type']??'image');
                $attachments[]=['o:item'=>['o:id'=>$item->id()],'o:media'=>['o:id'=>$media->id()],'o:caption'=>$a['caption']];
                $mediaResolutions[]=['type'=>$resolvedType,'remote_item_id'=>$remoteItemId,'local_item_id'=>(int)$item->id(),'media_id'=>(int)$media->id(),'method'=>$resolution['method']];
                if (!empty($resolution['equivalent_selection'])) {
                    $requiresEquivalentMediaReview=true;
                    $usedEquivalentChoices[$attachmentIndex]=true;
                }
                if (isset($resolution['evidence_fingerprint'])) $mediaResolutions[array_key_last($mediaResolutions)]['evidence_fingerprint']=$resolution['evidence_fingerprint'];
                if (isset($resolution['remote_file_id'])) $mediaResolutions[count($mediaResolutions)-1]['remote_file_id']=$resolution['remote_file_id'];
                $this->lastMediaResolutions=$mediaResolutions;
                if ($resolvedType==='image' && !$a['alt']) $warnings[]='Review alt text for item '.$item->id().'.';
            }
            $mediaBlock=['o:layout'=>'media','o:data'=>['layout'=>'','media_display'=>$layout[1]==='layout-gallery'?'thumbnail':'','thumbnail_type'=>$layout[1]==='layout-gallery'?'square':'large','show_title_option'=>'no_title'],'o:attachment'=>$attachments];
            $doc=new \DOMDocument(); $doc->loadHTML('<?xml encoding="UTF-8">'.$b['html'],LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
            $xp=new \DOMXPath($doc);
            $body=$doc->getElementsByTagName('body')->item(0);
            $relocatedFallbacks=[]; $validEmbed=(bool)$supportedExternalMedia;
            $embedDetails=[];
            foreach ($b['embeds']??[] as $embed) $embedDetails[$embed['source_hash']]=$embed;
            foreach (iterator_to_array($xp->query('//iframe')) as $iframe) {
                if (self::describePdfViewer($iframe->getAttribute('src'),$host)['valid']) {
                    $iframe->parentNode->removeChild($iframe);
                    continue;
                }
                $relocate=false;
                for ($ancestor=$iframe->parentNode; $ancestor instanceof \DOMElement; $ancestor=$ancestor->parentNode) {
                    if (preg_match('~(?:^|\s)(?:exhibit-items|gallery)(?:\s|$)~',$ancestor->getAttribute('class'))
                        || in_array(strtolower($ancestor->tagName),['nav','form','object','embed','script','style','svg'],true)) {
                        $relocate=true;
                        break;
                    }
                }
                if ($relocate) {
                    $details=$embedDetails[hash('sha256',$iframe->getAttribute('src'))]??[];
                    if (($details['caption_html']??false)===null) throw new \RuntimeException('Ambiguous caption for embedded multimedia content.');
                    $validEmbed=$validEmbed || self::describeEmbed($iframe)['valid'];
                    $relocatedFallbacks[]=$this->iframeFallback($iframe,$details);
                    $iframe->parentNode->replaceChild($doc->createComment('embed fallback relocated'),$iframe);
                }
            }
            foreach (iterator_to_array($xp->query('//a[@href][.//img] | //*[contains(concat(" ",normalize-space(@class)," ")," exhibit-item-caption ")]')) as $n) {
                if ($n->nodeName==='a' && trim($n->textContent)!=='') $warnings[]='Text inside an image link was removed; review the source.';
                if ($n->parentNode) $n->parentNode->removeChild($n);
            }
            $sourceHtml=''; $sourceWarnings=[];
            foreach ($body->childNodes as $n) $sourceHtml.=$this->safeText($n,$context,$sourceWarnings);
            $sourceHasText=trim(strip_tags($sourceHtml))!=='';
            foreach (iterator_to_array($xp->query('//iframe')) as $iframe) {
                if (self::describePdfViewer($iframe->getAttribute('src'),$host)['valid']) {
                    $iframe->parentNode->removeChild($iframe);
                    continue;
                }
                $details=$embedDetails[hash('sha256',$iframe->getAttribute('src'))]??[];
                if (($details['caption_html']??false)===null) throw new \RuntimeException('Ambiguous caption for embedded multimedia content.');
                $embed=self::describeEmbed($iframe);
                $validEmbed=$validEmbed || $embed['valid'];
                $iframe->parentNode->replaceChild($this->iframeFallback($iframe,$details),$iframe);
            }
            foreach ($relocatedFallbacks as $fallback) $body->appendChild($fallback);
            $html='';
            // Rebuild only safe text formatting; no remote attributes or executable HTML.
            $warnings=array_merge($warnings,$b['format_warnings']??[]);
            foreach ($body->childNodes as $n) $html.=$this->safeText($n,$context,$warnings);
            $hasText=trim(strip_tags($html))!=='' || str_contains($html,' id="eei-');
            $substantiveContent=$substantiveContent || $sourceHasText || (bool)$attachments || $validEmbed || $mapListBlock!==null;
            $textBlock=['o:layout'=>'html','o:data'=>['html'=>$html]];
            $settings=implode(' ',$b['settings']);
            if ($isMapLayout && $mapListBlock!==null) {
                if ($mapBlock!==null) $blocks[]=$this->gridBlock($mapBlock,12,'1');
                $blocks[]=$this->gridBlock($mapListBlock,12,'1');
                $blocks[]=$this->gridBlock($mapMediaBlock,12,'1');
                if ($hasText) $blocks[]=$this->gridBlock($textBlock,12,'1');
            } elseif (in_array($layout[1],['layout-file-text','layout-file'],true) && $attachments && $hasText && preg_match('~(?:^|\s)(left|right)(?:\s|$)~',$settings,$side)) {
                $pair=$side[1]==='right' ? [$this->gridBlock($textBlock,7,'1'),$this->gridBlock($mediaBlock,5)] : [$this->gridBlock($mediaBlock,5,'1'),$this->gridBlock($textBlock,7)];
                array_push($blocks,...$pair);
            } elseif ($layout[1]==='layout-gallery') {
                // Keep each source gallery on its own full-width grid row.
                $mediaBlock['o:data']['layout']='horizontal';
                if ($attachments && count($attachments)===1) {
                    $mediaBlock['o:data']['layout']='';
                    $blocks[]=$this->gridBlock($mediaBlock,3,'1');
                } elseif ($attachments) $blocks[]=$this->gridBlock($mediaBlock,12,'1');
                if ($hasText) $blocks[]=$this->gridBlock($textBlock,12,'1');
            } else {
                if ($attachments) $blocks[]=$this->gridBlock($mediaBlock,12,'1');
                if ($hasText) $blocks[]=$this->gridBlock($textBlock,12,'1');
            }
            } catch (SourceRateLimitException $e) { throw $e;
            } catch (MediaResolutionException $e) {
                throw new MediaResolutionException(
                    $this->blockDiagnostic($blockIndex+1,$b,$e->getMessage()),
                    $e->status,
                    $e->localItemId,
                    $e->candidateMediaIds,
                    $e->mediaType,
                    $e->equivalentMediaCandidates,
                    $e->attachmentIndex,
                    $e->remoteFileId,
                    $e->remoteItemId
                );
            } catch (\Throwable $e) {
                throw new \RuntimeException($this->blockDiagnostic($blockIndex+1,$b,$e->getMessage()),0,$e);
            }
        }
        foreach ($preview['standalone_embeds']??[] as $embed) {
            $fallback='<p>'.htmlspecialchars($embed['provider'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').' interactive content was not part of a recognized source block. ';
            if ($embed['valid']) {
                $fallback.='<a href="'.htmlspecialchars($embed['url'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">'.htmlspecialchars('Open '.$embed['title'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</a>';
                $substantiveContent=true;
            } else {
                $fallback.='Unsupported embedded content was not imported; review the original page.';
            }
            $blocks[]=$this->gridBlock(['o:layout'=>'html','o:data'=>['html'=>$fallback.'</p>']],12,'1');
            $warnings[]=$embed['valid']?$embed['provider'].' content is represented by a reviewed, accessible link; native iframe rendering is not supported by this importer.':'Unsupported external embed detected; its interactive content was not imported.';
        }
        if (!$substantiveContent) {
            $emptyBlockDiagnostics=$warnings?implode(' ',$warnings).' ':'';
            throw new \RuntimeException($emptyBlockDiagnostics.'No importable substantive content remains; unsupported or empty source content cannot create a title-only page.');
        }
        foreach ($equivalentMediaChoices as $choiceIndex=>$_) {
            if (!isset($usedEquivalentChoices[$choiceIndex])) {
                throw new \RuntimeException('Equivalent media selection did not match a verified attachment; run preflight again.');
            }
        }
        foreach ($preview['embeds']??[] as $embed) {
            if ($embed['valid']) $warnings[]=$embed['provider'].' content is represented by a reviewed, accessible link; native iframe rendering is not supported by this importer.';
            else $warnings[]='Unsupported external embed detected; its interactive content was not imported.';
        }
        $requiresEmbedReview=!empty($preview['embeds']) || $requiresMapReview;
        if (!empty($preview['embeds'])) $warnings[]='Administrator review and explicit approval are required before creating a page containing external embed fallbacks.';
        if ($requiresMapReview) $warnings[]='Administrator review and explicit approval are required before creating a page containing a map or static map fallback.';
        $this->checkPreservedHtml($blocks,$warnings,$context);
        $warnings=array_values(array_unique($warnings));
        return ['blocks'=>$blocks,'layout_data'=>$grid,'slug'=>$slug,'warnings'=>$warnings,'media_resolutions'=>$mediaResolutions,'map_resolutions'=>$mapResolutions,'requires_embed_review'=>$requiresEmbedReview,'requires_empty_page_review'=>false,'requires_equivalent_media_review'=>$requiresEquivalentMediaReview,'fingerprint'=>hash('sha256',json_encode([$preview['url'],$preview['resolved_url'],$preview['title'],$grid,$blocks,$mediaResolutions,$mapResolutions,$warnings,$requiresEmbedReview,$requiresEquivalentMediaReview],JSON_THROW_ON_ERROR))];
    }
    private function mappingAvailable(): bool
    {
        $module=$this->moduleManager ? $this->moduleManager->getModule('Mapping') : false;
        return $module && $module->getState()===\Omeka\Module\Manager::STATE_ACTIVE
            && $module->getDb('version')==='2.4.1' && $module->getIni('version')==='2.4.1';
    }
    private function nativeMapBlock(array $markers): array
    {
        $features=[]; $latitudes=[]; $longitudes=[];
        foreach ($markers as $marker) {
            $latitudes[]=$marker['latitude']; $longitudes[]=$marker['longitude'];
            $plainCaption=html_entity_decode(strip_tags(preg_replace('~</p>~i',"\n",$marker['caption'])),ENT_QUOTES|ENT_HTML5,'UTF-8');
            $features[]=['type'=>'Feature','geometry'=>['type'=>'Point','coordinates'=>[$marker['longitude'],$marker['latitude']]],'properties'=>['title'=>$marker['title'],'caption'=>trim($plainCaption)]];
        }
        $geojson=json_encode(['type'=>'FeatureCollection','features'=>$features],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $bounds=implode(',',[min($longitudes),min($latitudes),max($longitudes),max($latitudes)]);
        return ['o:layout'=>'mappingMap','o:data'=>['bounds'=>$bounds,'max_zoom'=>14,'overlay_mode'=>'inclusive','overlays'=>[[
            'type'=>'geojson','label'=>'Exhibition locations','geojson'=>$geojson,'open'=>true,'property_key_label'=>'title','property_key_comment'=>'caption','show_property_list'=>false,
        ]]]];
    }
    private function mapLocationList(array $markers,bool $mappingAvailable): string
    {
        $notice=$mappingAvailable
            ? 'The interactive map requires the Mapping module. If the map or its tiles are unavailable, use the locations and verified media below.'
            : 'Interactive map unavailable during import: Mapping 2.4.1 was unavailable or unsupported. The locations and verified media are provided below as a static alternative.';
        $html='<p>'.$notice.'</p><p>Locations in source order; verified media and local document links follow in the same order:</p><ol>';
        foreach ($markers as $marker) {
            $html.='<li>'.htmlspecialchars($marker['title'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').' (latitude '.$marker['latitude'].', longitude '.$marker['longitude'].')';
            if (($marker['media_type']??'image')==='pdf' && is_string($marker['document_url']??null)) {
                $html.=' — <a href="'.htmlspecialchars($marker['document_url'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'">Open verified local document</a>';
            }
            $html.='</li>';
        }
        $html.='</ol>';
        if (!$this->purifier) return $html;
        $purified=$this->purifier->purify($html);
        $extract=function($value) {
            $doc=new \DOMDocument();
            $doc->loadHTML('<?xml encoding="UTF-8"><div>'.$value.'</div>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
            $xp=new \DOMXPath($doc);
            $lists=$xp->query('//ol');
            if ($lists->length!==1) return null;
            $items=$xp->query('./li',$lists->item(0));
            $texts=[];
            $links=[];
            foreach ($items as $item) $texts[]=trim($item->textContent);
            foreach ($xp->query('//ol/li/a[@href]') as $link) $links[]=$link->getAttribute('href');
            return [trim($doc->getElementsByTagName('div')->item(0)->textContent),$texts,$links];
        };
        $before=$extract($html);
        if ($before===null || $before!==$extract($purified)) throw new \RuntimeException('The configured HTML purifier cannot preserve the accessible map location list.');
        return $purified;
    }
    private function resolveMedia($host,$remoteItemId,$imageUrl,$item,$selectedMediaId=null,$attachmentIndex=null)
    {
        $localItemId=(int)$item->id();
        $media=$item->media();
        if (!is_iterable($media)) throw new \RuntimeException('Local item media collection is unavailable.');
        $media=array_values(is_array($media)?$media:iterator_to_array($media));
        if (!$media) throw new MediaResolutionException('Missing media: the mapped local item has no media files.','missing',$localItemId);
        foreach ($media as $localMedia) {
            if (!method_exists($localMedia,'item')) throw new \RuntimeException('Local media ownership cannot be verified.');
            $owner=$localMedia->item();
            if (!$owner || (int)$owner->id()!==$localItemId) throw new \RuntimeException('Local media ownership does not match the mapped item.');
        }
        try {
            $files=$this->remoteFiles($host,$remoteItemId);
        } catch (SourceRateLimitException|MapRequestLimitException $e) { throw $e;
        } catch (RemoteFileOwnershipException $e) {
            throw new MediaResolutionException('Missing media: Classic Files API returned a file associated with a different item.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$media));
        } catch (\RuntimeException|\JsonException $e) {
            if (count($media)===1 && !self::isPdfMedia($media[0])) return ['media'=>$media[0],'method'=>'Single-media fallback (Classic Files API unavailable)'];
            if (count($media)===1) throw new MediaResolutionException('Missing PDF media: Classic Files API metadata is unavailable, so an image derivative cannot verify a PDF original.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$media),'pdf');
            throw new MediaResolutionException('Missing media: Classic Files API metadata is unavailable; multiple local media files cannot be resolved.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$media));
        }
        $imageIdentity=self::mediaUrlIdentity($imageUrl,$host);
        $matched=[];
        if ($imageIdentity!==null) {
            foreach ($files as $file) {
                foreach (self::fileUrlValues($file['file_urls']??null) as $url) {
                    if (self::mediaUrlIdentity($url,$host)===$imageIdentity) { $matched[]=$file; break; }
                }
            }
        }
        if (count($matched)>1) throw new MediaResolutionException('Ambiguous media: multiple Classic file records match this exhibition image.','ambiguous',$localItemId,array_map(fn($m)=>(int)$m->id(),$media));
        if (!$matched) {
            if (count($media)===1 && !self::isPdfMedia($media[0])) return ['media'=>$media[0],'method'=>'Single-media fallback (no matching file metadata)'];
            if (count($media)===1) throw new MediaResolutionException('Missing PDF media: the image derivative has no matching Classic PDF original metadata.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$media),'pdf');
            throw new MediaResolutionException('Missing media: no Classic file record matches this exhibition image.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$media));
        }
        $file=$matched[0];
        $remoteMime=strtolower((string)($file['mime_type']??''));
        $remoteIsPdf=in_array($remoteMime,['application/pdf','application/x-pdf'],true);
        if (count($media)===1 && self::isPdfMedia($media[0]) && !$remoteIsPdf) {
            throw new MediaResolutionException('Unsupported PDF media: Classic file MIME metadata does not confirm the PDF original type.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$media),'pdf');
        }
        $signals=[];
        if (isset($file['original_filename']) && is_string($file['original_filename'])) {
            $originalFilename=$file['original_filename'];
            if ($remoteIsPdf) {
                $signals[]=['value'=>$originalFilename,'filename'=>!preg_match('~^(?:https?:)?//~i',$originalFilename)];
            } elseif ($remoteMime==='' && preg_match('~^(?:https?:)?//~i',$originalFilename)) {
                $signals[]=['value'=>$originalFilename,'filename'=>false];
            } elseif (self::validImageFilename($originalFilename,$remoteMime)) {
                $signals[]=['value'=>$originalFilename,'filename'=>true];
            }
        }
        $originalUrls=$file['file_urls']['original']??null;
        foreach (self::fileUrlValues($originalUrls) as $url) $signals[]=['value'=>$url,'filename'=>false];
        if (!$signals && count($media)===1 && !$remoteIsPdf && !self::isPdfMedia($media[0])) return ['media'=>$media[0],'method'=>'Single-media fallback (Classic source metadata unavailable)'];
        $candidate=[];
        $filenameCandidates=[];
        $exactUrlCandidates=[];
        foreach ($media as $localMedia) {
            $source=method_exists($localMedia,'source')?(string)$localMedia->source():'';
            foreach ($signals as $signal) {
                if ($signal['filename'] && self::sourceMatchesFilename($source,$signal['value'],$host)) {
                    $filenameCandidates[]=$localMedia;
                } elseif (!$signal['filename'] && self::mediaUrlIdentity($source,$host)!==null
                    && self::mediaUrlIdentity($source,$host)===self::mediaUrlIdentity($signal['value'],$host)) {
                    $exactUrlCandidates[]=$localMedia;
                }
            }
        }
        $filenameCandidates=array_values(array_unique($filenameCandidates,SORT_REGULAR));
        $exactUrlCandidates=array_values(array_unique($exactUrlCandidates,SORT_REGULAR));
        $candidate=count($exactUrlCandidates)===1
            ? $exactUrlCandidates
            : array_values(array_unique(array_merge($exactUrlCandidates,$filenameCandidates),SORT_REGULAR));
        if (count($candidate)===1) {
            if ($selectedMediaId!==null) {
                throw new MediaResolutionException('Equivalent media candidates changed; run preflight again.','ambiguous',$localItemId,array_map(fn($m)=>(int)$m->id(),$candidate));
            }
            $localIsPdf=self::isPdfMedia($candidate[0]);
            if ($remoteIsPdf && !$localIsPdf) {
                throw new MediaResolutionException('Missing PDF media: Classic metadata identifies a PDF but the matched local media is not a verified PDF.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$candidate),'pdf');
            }
            if ($localIsPdf && !$remoteIsPdf) {
                throw new MediaResolutionException('Unsupported PDF media: Classic file MIME metadata does not confirm the PDF original type.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$candidate),'pdf');
            }
            if (!$remoteIsPdf && str_starts_with($remoteMime,'image/')
                && (!method_exists($candidate[0],'mediaType') || strtolower((string)$candidate[0]->mediaType())!==$remoteMime)) {
                throw new MediaResolutionException('Missing image media: exact source identity has a conflicting local MIME type.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$candidate));
            }
            $localSource=method_exists($candidate[0],'source')?(string)$candidate[0]->source():'';
            $localSourceUrlMatched=false;
            foreach ($signals as $signal) {
                if (!$signal['filename'] && self::mediaUrlIdentity($localSource,$host)!==null
                    && self::mediaUrlIdentity($localSource,$host)===self::mediaUrlIdentity($signal['value'],$host)) {
                    $localSourceUrlMatched=true;
                    break;
                }
            }
            if (!$localSourceUrlMatched && count($filenameCandidates)===1 && !$remoteIsPdf) {
                try {
                    $verified=$this->resolveMapImageByChecksum($host,$remoteItemId,$item,$media,$files,$file,$imageIdentity,'image');
                } catch (SourceRateLimitException|MapRequestLimitException $e) {
                    throw $e;
                } catch (MediaResolutionException $e) {
                    throw $e;
                } catch (\RuntimeException $e) {
                    throw new MediaResolutionException(
                        'Missing image media: filename-only Classic metadata could not be checksum verified.',
                        'missing',
                        $localItemId,
                        [(int)$candidate[0]->id()],
                        'image'
                    );
                }
                return $verified;
            }
            return [
                'media'=>$candidate[0],
                'type'=>$remoteIsPdf?'pdf':'image',
                'method'=>$remoteIsPdf?'Classic PDF original verified from file MIME and original source metadata':'Exact Classic file source match',
            ];
        }
        $candidateIds=array_map(fn($m)=>(int)$m->id(),count($candidate)?$candidate:$media);
        if (count($candidate)>1) {
            if (!$remoteIsPdf) {
                try {
                    $equivalent=$this->verifiedEquivalentMediaCandidates($host,$remoteItemId,$item,$media,$files,$file,$imageIdentity,$candidate);
                } catch (SourceRateLimitException|MapRequestLimitException $e) {
                    throw $e;
                } catch (\RuntimeException $e) {
                    throw new MediaResolutionException('Ambiguous media: matching local records could not be verified as equivalent.','ambiguous',$localItemId,$candidateIds);
                }
                $equivalentIds=array_column($equivalent['candidates'],'media_id');
                if ($selectedMediaId===null) {
                    throw new MediaResolutionException(
                        'Equivalent media candidates were verified, but one must be selected explicitly.',
                        'ambiguous',
                        $localItemId,
                        $equivalentIds,
                        'image',
                        $equivalent['candidates'],
                        $attachmentIndex,
                        (int)$file['id'],
                        (int)$remoteItemId
                    );
                }
                foreach ($equivalent['candidates'] as $candidateDetails) {
                    if ($candidateDetails['media_id']!==$selectedMediaId) continue;
                    foreach ($candidate as $localMedia) {
                        if ((int)$localMedia->id()!==$selectedMediaId) continue;
                        return [
                            'media'=>$localMedia,
                            'type'=>'image',
                            'method'=>'Administrator-confirmed equivalent media; Classic MD5 and local SHA-256 verified',
                            'remote_file_id'=>(int)$file['id'],
                            'equivalent_selection'=>true,
                            'evidence_fingerprint'=>$equivalent['fingerprint'],
                        ];
                    }
                }
                throw new MediaResolutionException(
                    'Selected media is not among the currently verified equivalent candidates.',
                    'ambiguous',
                    $localItemId,
                    $equivalentIds,
                    'image',
                    $equivalent['candidates'],
                    $attachmentIndex,
                    (int)$file['id'],
                    (int)$remoteItemId
                );
            }
            throw new MediaResolutionException(
                'Ambiguous PDF media: the Classic PDF file source matches multiple local media records.',
                'ambiguous',
                $localItemId,
                $candidateIds,
                'pdf'
            );
        }
        if ($selectedMediaId!==null) throw new MediaResolutionException('Equivalent media candidates are no longer available; run preflight again.','ambiguous',$localItemId,$candidateIds);
        if ($remoteIsPdf) {
            throw new MediaResolutionException('Missing PDF media: the verified Classic PDF original has no exact matching local PDF source.','missing',$localItemId,$candidateIds,'pdf');
        }
        throw new MediaResolutionException('Missing media: the matched Classic file has no source matching a local media file.','missing',$localItemId,$candidateIds);
    }
    private function validatedMapCaption(string $caption): string
    {
        if ($caption==='' || !$this->purifier) return $caption;
        $purified=$this->purifier->purify($caption);
        $paragraphTexts=function($html) {
            $doc=new \DOMDocument();
            $doc->loadHTML('<?xml encoding="UTF-8"><div>'.$html.'</div>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
            $root=$doc->getElementsByTagName('body')->item(0)->firstChild;
            $texts=[];
            foreach ($root->childNodes as $child) {
                if ($child instanceof \DOMText && trim($child->nodeValue)==='') continue;
                if (!$child instanceof \DOMElement || $child->tagName!=='p' || $child->getElementsByTagName('*')->length) return null;
                $texts[]=$child->textContent;
            }
            return $texts;
        };
        if ($paragraphTexts($caption)!==$paragraphTexts($purified)) throw new \RuntimeException('The configured HTML purifier cannot preserve a map caption.');
        return $purified;
    }
    private function resolveMapMedia($host,$remoteItemId,$imageUrl,$item,$context='map')
    {
        $localItemId=(int)$item->id();
        $mediaLabel=$context==='map'?'map media':'image media';
        $cacheKey=json_encode([$host,$remoteItemId,self::mediaUrlIdentity($imageUrl,$host),$localItemId],JSON_THROW_ON_ERROR);
        if (isset($this->imageChecksumCache[$cacheKey])) return $this->imageChecksumCache[$cacheKey];
        $media=$item->media();
        if (!is_iterable($media)) throw new \RuntimeException('Local item media collection is unavailable.');
        $media=array_values(is_array($media)?$media:iterator_to_array($media));
        foreach ($media as $localMedia) {
            if (!method_exists($localMedia,'item')) throw new \RuntimeException('Local media ownership cannot be verified.');
            $owner=$localMedia->item();
            if (!$owner || (int)$owner->id()!==$localItemId) throw new \RuntimeException('Local media ownership does not match the mapped item.');
        }
        $this->mapRequestBudgetActive=true;
        if ($this->mapDeadline===null) $this->mapDeadline=microtime(true)+120;
        try {
            $files=$this->remoteFiles($host,$remoteItemId);
        } catch (SourceRateLimitException|MapRequestLimitException $e) { throw $e;
        } catch (\RuntimeException|\JsonException $e) {
            throw new MediaResolutionException('Missing '.$mediaLabel.': verified Classic file metadata is unavailable.','missing',$localItemId);
        }
        $identity=self::mediaUrlIdentity($imageUrl,$host);
        $matches=[];
        foreach ($files as $file) {
            foreach (self::fileUrlValues($file['file_urls']??null) as $url) {
                if ($identity!==null && self::mediaUrlIdentity($url,$host)===$identity) { $matches[]=$file; break; }
            }
        }
        if (count($matches)!==1) {
            $status=count($matches)>1?'ambiguous':'missing';
            throw new MediaResolutionException(ucfirst($status).' '.$mediaLabel.': the thumbnail must match exactly one Classic file.',$status,$localItemId);
        }
        $file=$matches[0];
        if (in_array(strtolower((string)($file['mime_type']??'')),['application/pdf','application/x-pdf'],true)) {
            $result=$this->resolveMapPdfByChecksum($host,$remoteItemId,$item,$media,$files,$file);
            $this->imageChecksumCache[$cacheKey]=$result;
            return $result;
        }
        if (!isset($file['mime_type']) || !is_string($file['mime_type']) || !str_starts_with(strtolower($file['mime_type']),'image/')) {
            throw new MediaResolutionException('Missing '.$mediaLabel.': the Classic file is not a verified image.','missing',$localItemId);
        }
        $urls=self::fileUrlValues($file['file_urls']['original']??null);
        if (isset($file['original_filename']) && is_string($file['original_filename'])
            && preg_match('~^(?:https?://|//|/)~i',$file['original_filename'])) $urls[]=$file['original_filename'];
        $originals=[];
        foreach ($urls as $url) {
            $urlIdentity=self::mediaUrlIdentity($url,$host);
            if ($urlIdentity!==null) $originals[$urlIdentity]=true;
        }
        $candidates=[]; $candidateSources=[];
        foreach ($media as $localMedia) {
            if (!method_exists($localMedia,'source') || !method_exists($localMedia,'mediaType')
                || strtolower((string)$localMedia->mediaType())!==strtolower($file['mime_type'])) continue;
            $source=(string)$localMedia->source();
            if (!preg_match('~^(?:https?://|//|/)~i',$source)) continue;
            $sourceIdentity=self::mediaUrlIdentity($source,$host);
            if ($sourceIdentity!==null && isset($originals[$sourceIdentity])) {
                $candidates[]=$localMedia;
                $candidateSources[]=$sourceIdentity;
            }
        }
        if ($candidates && isset($file['original_filename']) && is_string($file['original_filename'])) {
            foreach ($media as $localMedia) {
                if (method_exists($localMedia,'source') && $localMedia->source()===$file['original_filename']
                    && !in_array($localMedia,$candidates,true)) {
                    throw new MediaResolutionException('Ambiguous '.$mediaLabel.': both URL and filename-backed local images match the Classic file.','ambiguous',$localItemId);
                }
            }
        }
        if (!$candidates) {
            $result=$this->resolveMapImageByChecksum($host,$remoteItemId,$item,$media,$files,$file,$identity,$context);
            $this->imageChecksumCache[$cacheKey]=$result;
            return $result;
        }
        if (count($candidates)!==1) {
            $status=count($candidates)>1?'ambiguous':'missing';
            throw new MediaResolutionException(ucfirst($status).' '.$mediaLabel.': no unique local image has an exact verified Classic source URL.',$status,$localItemId,array_map(fn($m)=>(int)$m->id(),$candidates));
        }
        $matchingOriginals=0;
        foreach ($files as $record) {
            $recordUrls=self::fileUrlValues($record['file_urls']['original']??null);
            if (isset($record['original_filename']) && is_string($record['original_filename'])
                && preg_match('~^(?:https?://|//|/)~i',$record['original_filename'])) $recordUrls[]=$record['original_filename'];
            foreach ($recordUrls as $url) {
                if (self::mediaUrlIdentity($url,$host)===$candidateSources[0]) { ++$matchingOriginals; break; }
            }
        }
        if ($matchingOriginals!==1) throw new MediaResolutionException('Ambiguous '.$mediaLabel.': the local source URL identifies multiple Classic files.','ambiguous',$localItemId,[(int)$candidates[0]->id()]);
        if (!method_exists($candidates[0],'hasThumbnails') || !$candidates[0]->hasThumbnails()) {
            throw new MediaResolutionException('Missing '.$mediaLabel.': the verified local image has no thumbnail.','missing',$localItemId,[(int)$candidates[0]->id()]);
        }
        return ['media'=>$candidates[0],'remote_file_id'=>(int)$file['id'],'method'=>'Exact Classic thumbnail and local original URL'];
    }
    private function resolveMapPdfByChecksum($host,$remoteItemId,$item,array $media,array $files,array $file): array
    {
        $itemId=(int)$item->id();
        $filename=$file['original_filename']??null;
        if (!self::validPdfFilename($filename) || !isset($file['id']) || !is_numeric($file['id']) || (int)$file['id']<1) {
            throw new MediaResolutionException('Missing map media: the matching Classic PDF has no valid archival filename.','missing',$itemId,[],'pdf');
        }
        $originals=[];
        foreach (self::fileUrlValues($file['file_urls']['original']??null) as $url) {
            $identity=self::describePdfSourceUrl($url);
            if (!$identity['valid']) throw new \RuntimeException('Map PDF checksum candidate has an invalid Classic original URL.');
            $originals[$identity['identity']]=true;
        }
        if (count($originals)!==1) throw new MediaResolutionException('Ambiguous map media: the Classic PDF has missing or ambiguous original URLs.','ambiguous',$itemId,[],'pdf');
        $original=array_key_first($originals);
        $matchingIds=0;
        $matchingNames=0;
        foreach ($files as $record) {
            if ((int)($record['id']??0)===(int)$file['id']) ++$matchingIds;
            if (($record['original_filename']??null)===$filename) ++$matchingNames;
        }
        if ($matchingIds!==1 || $matchingNames!==1) {
            throw new MediaResolutionException('Ambiguous map media: Classic PDF identity or archival filename is not unique.','ambiguous',$itemId,[],'pdf');
        }
        $source='https://'.$host;
        $mappings=$this->db->fetchAllAssociative(
            'SELECT DISTINCT r.remote_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.item_id = ? AND r.endpoint IN (?, ?) AND r.remote_type = ?',
            [$itemId,$source.'/api',$source.'/api/','item']
        );
        if (count($mappings)!==1 || !isset($mappings[0]['remote_id']) || (string)$mappings[0]['remote_id']!==(string)$remoteItemId) {
            throw new \RuntimeException('Map PDF checksum candidate has missing or ambiguous source-specific item mappings.');
        }
        $owners=$this->db->fetchAllAssociative(
            'SELECT DISTINCT r.item_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.endpoint IN (?, ?) AND r.remote_type = ? AND r.remote_id = ?',
            [$source.'/api',$source.'/api/','item',$remoteItemId]
        );
        if (count($owners)!==1 || !isset($owners[0]['item_id']) || (string)$owners[0]['item_id']!==(string)$itemId) {
            throw new \RuntimeException('Map PDF checksum candidate has a missing or ambiguous reverse item mapping.');
        }
        $candidates=[];
        foreach ($media as $localMedia) {
            if (!method_exists($localMedia,'source') || !method_exists($localMedia,'mediaType')
                || !in_array(strtolower((string)$localMedia->mediaType()),['application/pdf','application/x-pdf'],true)) continue;
            $localSource=(string)$localMedia->source();
            $localIdentity=self::describePdfSourceUrl($localSource);
            if ($localSource===$filename || $localIdentity['valid'] && $localIdentity['identity']===$original) {
                $candidates[]=$localMedia;
            }
        }
        if (!$candidates) throw new MediaResolutionException('Missing map media: no item-owned local PDF matches the verified Classic document.','missing',$itemId,[],'pdf');
        if (count($candidates)>8) throw new \RuntimeException('PDF checksum fallback exceeded its local candidate limit.');
        $verified=[];
        $candidateErrors=[];
        $this->pdfFallbackActive=true;
        try {
            foreach ($candidates as $candidate) {
                try {
                    $localSource=(string)$candidate->source();
                    $allowedSources=$localSource===$filename?[]:[$localSource];
                    $this->verifyChecksumCandidate($candidate,$file,['application/pdf','application/x-pdf'],'PDF',$itemId,$filename,$allowedSources);
                    $verified[]=$candidate;
                } catch (\RuntimeException $e) {
                    $candidateErrors[]=$e;
                }
            }
        } finally {
            $this->pdfFallbackActive=false;
        }
        if (count($verified)!==1) {
            foreach ($candidateErrors as $candidateError) {
                if (str_contains($candidateError->getMessage(),'file read budget')
                    || str_contains($candidateError->getMessage(),'30-second')
                    || str_contains($candidateError->getMessage(),'time limit')) throw $candidateError;
            }
            throw new MediaResolutionException(
                count($verified)>1?'Ambiguous map media: multiple item-owned local PDFs match the Classic checksums.':'Missing map media: Classic PDF MIME, size, MD5 or local SHA-256 verification failed.',
                count($verified)>1?'ambiguous':'missing',
                $itemId,
                array_map(fn($candidate)=>(int)$candidate->id(),$verified),
                'pdf'
            );
        }
        $evidence=hash('sha256',json_encode([
            $remoteItemId,(int)$file['id'],$filename,$original,(int)$file['size'],
            strtolower($file['authentication']),$itemId,(int)$verified[0]->id(),strtolower($verified[0]->sha256()),
        ],JSON_THROW_ON_ERROR));
        $documentUrl=method_exists($verified[0],'originalUrl')?self::urlWithoutQuery($verified[0]->originalUrl()):null;
        if (!is_string($documentUrl) || $documentUrl==='' || !preg_match('~^https?://~i',$documentUrl)) {
            throw new MediaResolutionException('Missing map media: the verified local PDF has no safe local document URL.','missing',$itemId,[(int)$verified[0]->id()],'pdf');
        }
        return [
            'media'=>$verified[0],
            'remote_file_id'=>(int)$file['id'],
            'method'=>'Verified Classic PDF original_filename, legacy MD5 and local SHA-256',
            'type'=>'pdf',
            'document_url'=>$documentUrl,
            'evidence_fingerprint'=>$evidence,
        ];
    }
    private function verifiedEquivalentMediaCandidates($host,$remoteItemId,$item,array $media,array $files,array $file,$identity,array $candidates): array
    {
        $itemId=(int)$item->id();
        $filename=$file['original_filename']??null;
        $mime=strtolower((string)($file['mime_type']??''));
        $allowedMimes=['image/jpeg','image/png','image/gif','image/webp'];
        if (!self::validImageFilename($filename,$mime) || !in_array($mime,$allowedMimes,true)
            || !isset($file['id']) || !is_numeric($file['id']) || (int)$file['id']<1) {
            throw new \RuntimeException('Classic file identity or filename is invalid.');
        }
        if (count($candidates)<2 || count($candidates)>8) throw new \RuntimeException('Equivalent media candidate limit exceeded.');
        $candidateIds=array_map(fn($candidate)=>(int)$candidate->id(),$candidates);
        $cacheKey='equivalent:'.hash('sha256',json_encode([$host,$remoteItemId,$itemId,(int)$file['id'],$identity,$candidateIds],JSON_THROW_ON_ERROR));
        if (isset($this->imageChecksumCache[$cacheKey])) return $this->imageChecksumCache[$cacheKey];
        $originals=[];
        foreach (self::fileUrlValues($file['file_urls']['original']??null) as $url) {
            $urlIdentity=self::mediaUrlIdentity($url,$host);
            if ($urlIdentity===null || !preg_match('~^(?:https://|/)~i',$url)) throw new \RuntimeException('Classic original URL is invalid.');
            $originals[$urlIdentity]=true;
        }
        if (count($originals)!==1) throw new \RuntimeException('Classic original URL is missing or ambiguous.');
        $original=array_key_first($originals);
        $matchingOriginals=0;
        $matchingFileIds=0;
        foreach ($files as $record) {
            if ((int)($record['id']??0)===(int)$file['id']) ++$matchingFileIds;
            foreach (self::fileUrlValues($record['file_urls']['original']??null) as $url) {
                if (self::mediaUrlIdentity($url,$host)===$original) {
                    ++$matchingOriginals;
                    break;
                }
            }
        }
        if ($matchingFileIds!==1 || $matchingOriginals!==1) throw new \RuntimeException('Classic original URL does not identify one source file record.');

        $source='https://'.$host;
        $mappings=$this->db->fetchAllAssociative(
            'SELECT DISTINCT r.remote_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.item_id = ? AND r.endpoint IN (?, ?) AND r.remote_type = ?',
            [$itemId,$source.'/api',$source.'/api/','item']
        );
        if (count($mappings)!==1 || !isset($mappings[0]['remote_id']) || (string)$mappings[0]['remote_id']!==(string)$remoteItemId) {
            throw new \RuntimeException('Equivalent media has missing or ambiguous source-specific item mappings.');
        }
        $owners=$this->db->fetchAllAssociative(
            'SELECT DISTINCT r.item_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.endpoint IN (?, ?) AND r.remote_type = ? AND r.remote_id = ?',
            [$source.'/api',$source.'/api/','item',$remoteItemId]
        );
        if (count($owners)!==1 || !isset($owners[0]['item_id']) || (string)$owners[0]['item_id']!==(string)$itemId) {
            throw new \RuntimeException('Equivalent media has a missing or ambiguous reverse item mapping.');
        }
        if (!is_iterable($item->media())) throw new \RuntimeException('Equivalent media ownership could not be verified.');

        $candidateDetails=[];
        $candidateMetadata=null;
        $candidateIds=[];
        $this->imageChecksumStarted=hrtime(true);
        try {
            foreach ($candidates as $localMedia) {
                foreach (['id','item','source','mediaType','hasOriginal','hasThumbnails','size','sha256','filename','isPublic','mediaData','altText','altTextResolved','lang','displayTitle'] as $method) {
                    if (!method_exists($localMedia,$method)) throw new \RuntimeException('Equivalent media metadata is unavailable.');
                }
                $owner=$localMedia->item();
                if (!$owner || (int)$owner->id()!==$itemId || !$localMedia->hasThumbnails()) {
                    throw new \RuntimeException('Equivalent media has invalid parent ownership or no thumbnail.');
                }
                $localSource=(string)$localMedia->source();
                $sourceIdentity=self::mediaUrlIdentity($localSource,$host);
                if ($localSource!==$filename && ($sourceIdentity===null || $sourceIdentity!==$original)) {
                    throw new \RuntimeException('Equivalent media source does not match the verified Classic original.');
                }
                $allowedSources=[$filename];
                if ($sourceIdentity!==null && $sourceIdentity===$original) $allowedSources[]=$localSource;
                $this->verifyChecksumCandidate($localMedia,$file,[$mime],'Image',$itemId,$filename,$allowedSources);

                $metadata=[
                    'source'=>$localSource,
                    'is_public'=>$localMedia->isPublic(),
                    'data'=>$localMedia->mediaData(),
                    'title'=>$localMedia->displayTitle(),
                    'alt_text'=>$localMedia->altText(),
                    'resolved_alt_text'=>$localMedia->altTextResolved(),
                    'language'=>$localMedia->lang(),
                ];
                $metadataJson=json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
                if ($candidateMetadata!==null && !hash_equals($candidateMetadata,$metadataJson)) {
                    throw new \RuntimeException('Equivalent media has conflicting visibility, metadata or accessibility information.');
                }
                $candidateMetadata=$metadataJson;
                $mediaId=(int)$localMedia->id();
                if ($mediaId<1 || isset($candidateIds[$mediaId])) throw new \RuntimeException('Equivalent media IDs are invalid or duplicated.');
                $candidateIds[$mediaId]=true;
                $candidateDetails[]=[
                    'media_id'=>$mediaId,
                    'mime_type'=>strtolower((string)$localMedia->mediaType()),
                    'size'=>(int)$localMedia->size(),
                    'md5'=>strtolower((string)$file['authentication']),
                    'sha256'=>strtolower((string)$localMedia->sha256()),
                    'is_public'=>(bool)$localMedia->isPublic(),
                    'title'=>(string)$localMedia->displayTitle(),
                    'alt_text'=>(string)$localMedia->altTextResolved(),
                    'language'=>(string)$localMedia->lang(),
                ];
            }
        } finally {
            $this->imageChecksumElapsed+=hrtime(true)-$this->imageChecksumStarted;
            $this->imageChecksumStarted=null;
        }
        $evidence=hash('sha256',json_encode([
            $identity,$original,$remoteItemId,(int)$file['id'],$filename,(int)$file['size'],
            strtolower($file['authentication']),$candidateDetails,hash('sha256',$candidateMetadata),
        ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
        $result=['candidates'=>$candidateDetails,'fingerprint'=>$evidence];
        $this->imageChecksumCache[$cacheKey]=$result;
        return $result;
    }
    private function resolveMapImageByChecksum($host,$remoteItemId,$item,array $media,array $files,array $file,$identity,$context='map')
    {
        $itemId=(int)$item->id();
        $filename=$file['original_filename']??null;
        $mime=strtolower((string)($file['mime_type']??''));
        $mediaLabel=$context==='map'?'map media':'image media';
        $renamedPngWithImageExtension=$mime==='image/png' && is_string($filename) && preg_match('~\.jpe?g$~iD',$filename)===1;
        if (!self::validImageFilename($filename,$mime) && !$renamedPngWithImageExtension) {
            throw new MediaResolutionException('Missing '.$mediaLabel.': no supported Classic image filename is available.','missing',$itemId);
        }
        $originals=[];
        foreach (self::fileUrlValues($file['file_urls']['original']??null) as $url) {
            $urlIdentity=self::mediaUrlIdentity($url,$host);
            if ($urlIdentity===null || !preg_match('~^(?:https://|/)~i',$url)) throw new \RuntimeException('Image checksum candidate has invalid Classic original URLs.');
            $originals[$urlIdentity]=true;
        }
        if (count($originals)!==1) throw new \RuntimeException('Image checksum candidate has missing or ambiguous Classic original URLs.');
        $original=array_key_first($originals); $originalCount=0; $filenameCount=0;
        foreach ($files as $record) {
            if (($record['original_filename']??null)===$filename) ++$filenameCount;
            foreach (self::fileUrlValues($record['file_urls']['original']??null) as $url) {
                if (self::mediaUrlIdentity($url,$host)===$original) { ++$originalCount; break; }
            }
        }
        if ($originalCount!==1 || $filenameCount!==1) throw new MediaResolutionException('Ambiguous '.$mediaLabel.': Classic original URL or filename is not unique.','ambiguous',$itemId);
        $candidates=[];
        $exactFilenameMatches=[];
        foreach ($media as $localMedia) {
            if (method_exists($localMedia,'source') && $localMedia->source()===$filename) $exactFilenameMatches[]=$localMedia;
            if (!method_exists($localMedia,'item') || !$localMedia->item() || (int)$localMedia->item()->id()!==$itemId) continue;
            if (!method_exists($localMedia,'mediaType') || strtolower((string)$localMedia->mediaType())!==$mime) continue;
            if (!method_exists($localMedia,'hasThumbnails') || !$localMedia->hasThumbnails()) continue;
            $candidates[]=$localMedia;
        }
        if (count($exactFilenameMatches)>1) {
            throw new MediaResolutionException('Ambiguous '.$mediaLabel.': multiple local images have the Classic filename.','ambiguous',$itemId,array_map(fn($m)=>(int)$m->id(),$exactFilenameMatches));
        }
        if (!$candidates) throw new MediaResolutionException('Missing '.$mediaLabel.': no item-owned local image has the verified Classic MIME type.','missing',$itemId);
        $source='https://'.$host;
        $mappings=$this->db->fetchAllAssociative(
            'SELECT DISTINCT r.remote_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.item_id = ? AND r.endpoint IN (?, ?) AND r.remote_type = ?',
            [$itemId,$source.'/api',$source.'/api/','item']
        );
        if (count($mappings)!==1 || !isset($mappings[0]['remote_id']) || (string)$mappings[0]['remote_id']!==(string)$remoteItemId) throw new \RuntimeException('Image checksum candidate has missing or ambiguous source-specific item mappings.');
        $owners=$this->db->fetchAllAssociative(
            'SELECT DISTINCT r.item_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.endpoint IN (?, ?) AND r.remote_type = ? AND r.remote_id = ?',
            [$source.'/api',$source.'/api/','item',$remoteItemId]
        );
        if (count($owners)!==1 || !isset($owners[0]['item_id']) || (string)$owners[0]['item_id']!==(string)$itemId) throw new \RuntimeException('Image checksum candidate has a missing or ambiguous reverse item mapping.');
        $local=$candidates[0];
        if (!method_exists($local,'hasThumbnails') || !$local->hasThumbnails()) throw new \RuntimeException('Image checksum candidate has no local thumbnail.');
        $this->imageChecksumStarted=hrtime(true);
        $verified=[];
        $candidateErrors=[];
        try {
            foreach ($candidates as $candidate) {
                try {
                    $allowedSources=[(string)(method_exists($candidate,'source')?$candidate->source():'')];
                    $this->verifyChecksumCandidate($candidate,$file,[$mime],'Image',$itemId,$filename,$allowedSources);
                    $verified[]=$candidate;
                } catch (\RuntimeException $e) {
                    $candidateErrors[]=$e;
                    continue;
                }
            }
        } finally {
            $this->imageChecksumElapsed+=hrtime(true)-$this->imageChecksumStarted;
            $this->imageChecksumStarted=null;
        }
        if (count($verified)!==1) {
            foreach ($candidateErrors as $candidateError) {
                if (str_contains($candidateError->getMessage(),'file read budget')
                    || str_contains($candidateError->getMessage(),'30-second')
                    || str_contains($candidateError->getMessage(),'time limit')) {
                    throw $candidateError;
                }
            }
            throw new MediaResolutionException(
                count($verified)>1?'Ambiguous '.$mediaLabel.': multiple item-owned local images match the Classic file checksums.':'Missing '.$mediaLabel.': Classic checksum verification failed or no item-owned local image matches the Classic MIME, size and checksums.',
                count($verified)>1?'ambiguous':'missing',
                $itemId,
                array_map(fn($m)=>(int)$m->id(),$verified)
            );
        }
        $local=$verified[0];
        $evidence=hash('sha256',json_encode([$identity,$original,$remoteItemId,(int)$file['id'],$filename,(int)$file['size'],strtolower($file['authentication']),(int)$local->id(),strtolower($local->sha256())],JSON_THROW_ON_ERROR));
        return ['media'=>$local,'remote_file_id'=>(int)$file['id'],'method'=>'Renamed or mismatched archival filename; Classic MIME, size, legacy MD5 and local SHA-256 verified','evidence_fingerprint'=>$evidence];
    }
    private static function isPdfMedia($media): bool
    {
        return is_object($media) && method_exists($media,'mediaType')
            && in_array(strtolower((string)$media->mediaType()),['application/pdf','application/x-pdf'],true);
    }
    private static function validAudioFilename($filename): bool
    {
        return is_string($filename) && strlen($filename)<=255
            && trim($filename)===$filename
            && preg_match('~^[^/\\\\\x00-\x1f\x7f]+\.mp3$~iD',$filename)===1;
    }
    private function resolveAudioBySource($host,$audioUrl,$source,$fallbackFilename=null)
    {
        $parts=parse_url($audioUrl);
        if ($parts===false || strtolower($parts['scheme']??'')!=='https' || !isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])
            || filter_var($parts['host'],FILTER_VALIDATE_IP)!==false
            || !preg_match('~^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$~iD',$parts['host'])
            || !preg_match('~\.mp3$~iD',rawurldecode($parts['path']??''))) {
            throw new MediaResolutionException('Missing audio media: the source is not a validated HTTPS MP3 URL.','missing',0,[],'audio');
        }
        $identity=self::mediaUrlIdentity($audioUrl,$host);
        if ($identity===null) throw new MediaResolutionException('Missing audio media: the MP3 source URL could not be normalized safely.','missing',0,[],'audio');
        $urlFilename=rawurldecode(basename($parts['path']));
        $filenames=[];
        if (self::validAudioFilename($urlFilename)) $filenames[strtolower($urlFilename)]=true;
        if (self::validAudioFilename($fallbackFilename)) $filenames[strtolower($fallbackFilename)]=true;
        if (!$filenames) throw new MediaResolutionException('Missing audio media: no safe MP3 filename is available.','missing',0,[],'audio');
        $candidates=$this->db->fetchAllAssociative(
            'SELECT DISTINCT m.id AS media_id, m.item_id, m.source, m.media_type FROM media m INNER JOIN item i ON i.id = m.item_id INNER JOIN omekaimport_record r ON r.item_id = m.item_id WHERE LOWER(m.media_type) IN (?, ?, ?, ?, ?) AND m.source IS NOT NULL AND r.endpoint IN (?, ?) AND r.remote_type = ?',
            ['audio/mpeg','audio/mp3','audio/mpeg3','audio/x-mpeg','audio/x-mpeg-3',$source.'/api',$source.'/api/','item']
        );
        $matches=[];
        foreach ($candidates as $candidate) {
            if (!isset($candidate['media_id'],$candidate['item_id'],$candidate['source'],$candidate['media_type'])
                || !ctype_digit((string)$candidate['media_id']) || !ctype_digit((string)$candidate['item_id'])) continue;
            $sourceValue=(string)$candidate['source'];
            $localFilename=preg_match('~^(?:https?:)?//~i',$sourceValue)
                ? rawurldecode(basename((string)parse_url($sourceValue,PHP_URL_PATH)))
                : $sourceValue;
            if (!isset($filenames[strtolower($localFilename)])) continue;
            $itemId=(int)$candidate['item_id'];
            $mappings=$this->db->fetchAllAssociative(
                'SELECT DISTINCT r.remote_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.item_id = ? AND r.endpoint IN (?, ?) AND r.remote_type = ?',
                [$itemId,$source.'/api',$source.'/api/','item']
            );
            if (count($mappings)!==1 || !isset($mappings[0]['remote_id'])) continue;
            $remoteId=(int)$mappings[0]['remote_id'];
            $owners=$this->db->fetchAllAssociative(
                'SELECT DISTINCT r.item_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.endpoint IN (?, ?) AND r.remote_type = ? AND r.remote_id = ?',
                [$source.'/api',$source.'/api/','item',$remoteId]
            );
            if (count($owners)!==1 || (int)($owners[0]['item_id']??0)!==$itemId) continue;
            $files=$this->remoteFiles($host,$remoteId);
            $fileMatches=[];
            foreach ($files as $file) {
                $originals=self::fileUrlValues($file['file_urls']['original']??null);
                $originalMatched=false;
                foreach ($originals as $original) {
                    if (self::mediaUrlIdentity($original,$host)===$identity) {
                        $originalMatched=true;
                        break;
                    }
                }
                if (!$originalMatched) continue;
                if (($file['mime_type']??null)===null || !in_array(strtolower((string)$file['mime_type']),['audio/mpeg','audio/mp3','audio/mpeg3','audio/x-mpeg','audio/x-mpeg-3'],true)) continue;
                if (($file['original_filename']??null)!==$localFilename && ($file['original_filename']??null)!==$fallbackFilename) continue;
                $fileMatches[]=$file;
            }
            if (count($fileMatches)!==1) continue;
            $file=$fileMatches[0];
            $item=$this->api->read('items',$itemId)->getContent();
            if ((int)$item->id()!==$itemId || !is_iterable($item->media())) continue;
            $mediaMatches=[];
            foreach ($item->media() as $media) {
                if ((int)$media->id()!==(int)$candidate['media_id']) continue;
                if (!method_exists($media,'item') || (int)$media->item()->id()!==$itemId) continue;
                if (!method_exists($media,'mediaType') || !in_array(strtolower((string)$media->mediaType()),['audio/mpeg','audio/mp3','audio/mpeg3','audio/x-mpeg','audio/x-mpeg-3'],true)) continue;
                if (method_exists($media,'size') && (string)$media->size()!==(string)($file['size']??'')) continue;
                $mediaMatches[]=$media;
            }
            if (count($mediaMatches)!==1) continue;
            $matches[]=['item'=>$item,'media'=>$mediaMatches[0],'remote_item_id'=>$remoteId,'method'=>'Exact Classic MP3 URL, filename, MIME, size and source-specific ownership'];
        }
        if (count($matches)!==1) {
            throw new MediaResolutionException(
                count($matches)>1?'Ambiguous audio media: multiple verified Classic MP3 records exist.':'Missing audio media: no unambiguously verified Classic MP3 record exists.',
                count($matches)>1?'ambiguous':'missing',
                0,
                array_values(array_unique(array_map(fn($match)=>(int)$match['media']->id(),$matches))),
                'audio'
            );
        }
        return $matches[0];
    }
    private function resolvePdfMedia($host,$remoteItemId,$pdfUrl,$item)
    {
        $localItemId=(int)$item->id();
        $media=$item->media();
        if (!is_iterable($media)) throw new \RuntimeException('Local item media collection is unavailable.');
        $media=array_values(is_array($media)?$media:iterator_to_array($media));
        $pdfMedia=[];
        foreach ($media as $localMedia) {
            if (!method_exists($localMedia,'item')) throw new \RuntimeException('Local media ownership cannot be verified.');
            $owner=$localMedia->item();
            if (!$owner || (int)$owner->id()!==$localItemId) throw new \RuntimeException('Local media ownership does not match the mapped item.');
            if (method_exists($localMedia,'mediaType') && in_array(strtolower((string)$localMedia->mediaType()),['application/pdf','application/x-pdf'],true)) $pdfMedia[]=$localMedia;
        }
        $sourceInfo=self::describePdfSourceUrl($pdfUrl);
        if (!$sourceInfo['valid']) {
            throw new MediaResolutionException('Missing PDF media: the PdfEmbed source URL is not a validated HTTPS PDF.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$pdfMedia),'pdf');
        }
        $localMatches=[];
        foreach ($pdfMedia as $localMedia) {
            if (method_exists($localMedia,'source')) {
                $localSource=self::describePdfSourceUrl((string)$localMedia->source());
                if ($localSource['valid'] && $localSource['identity']===$sourceInfo['identity']) $localMatches[]=$localMedia;
            }
        }
        if (count($localMatches)>1) throw new MediaResolutionException('Ambiguous PDF media: multiple existing local PDF sources exactly match this embed URL.','ambiguous',$localItemId,array_map(fn($m)=>(int)$m->id(),$localMatches),'pdf');
        if (!$localMatches) throw new MediaResolutionException('Missing PDF media: no existing local PDF source exactly matches this embed URL.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$pdfMedia),'pdf');
        try {
            $files=$this->remoteFiles($host,$remoteItemId);
        } catch (SourceRateLimitException $e) { throw $e;
        } catch (RemoteFileOwnershipException $e) {
            throw new MediaResolutionException('Missing PDF media: Classic Files API returned a file associated with a different item.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$pdfMedia),'pdf');
        } catch (\RuntimeException|\JsonException $e) {
            throw new MediaResolutionException('Missing PDF media: Classic Files API metadata is unavailable; a PDF cannot be selected safely.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$pdfMedia),'pdf');
        }
        $matched=[];
        foreach ($files as $file) {
            $signals=[];
            $originalFilename=$file['original_filename']??null;
            if (is_string($originalFilename) && str_contains($originalFilename,'://')) $signals[]=$originalFilename;
            array_push($signals,...self::fileUrlValues($file['file_urls']['original']??null));
            foreach ($signals as $signal) {
                $identity=self::describePdfSourceUrl($signal);
                if ($identity['valid'] && $identity['identity']===$sourceInfo['identity']) { $matched[]=$file; break; }
            }
        }
        if (count($matched)>1) throw new MediaResolutionException('Ambiguous PDF media: multiple Classic file records match this PdfEmbed source.','ambiguous',$localItemId,array_map(fn($m)=>(int)$m->id(),$pdfMedia),'pdf');
        if (!$matched) throw new MediaResolutionException('Missing PDF media: no Classic file record matches this PdfEmbed source.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$pdfMedia),'pdf');
        $file=$matched[0];
        if (!in_array(strtolower((string)($file['mime_type']??'')),['application/pdf','application/x-pdf'],true)) {
            throw new MediaResolutionException('Unsupported PDF media: Classic file metadata does not confirm a PDF MIME type.','missing',$localItemId,array_map(fn($m)=>(int)$m->id(),$pdfMedia),'pdf');
        }
        return ['media'=>$localMatches[0],'method'=>'Exact embedded PDF URL match via Classic file metadata'];
    }
    private function resolvePdfByFilenameAndChecksum($host,$source,$identity,$expectedRemoteItemId=null,$filenameHint=null,$requireUrlIdentity=false)
    {
        $previousActive=$this->pdfFallbackActive;
        $this->pdfFallbackActive=true;
        try {
            return $this->resolvePdfByFilenameAndChecksumBounded($host,$source,$identity,$expectedRemoteItemId,$filenameHint,$requireUrlIdentity);
        } finally {
            $this->pdfFallbackActive=$previousActive;
        }
    }
    private function resolvePdfByFilenameAndChecksumBounded($host,$source,$identity,$expectedRemoteItemId=null,$filenameHint=null,$requireUrlIdentity=false)
    {
        $this->checkPdfFallbackBudget();
        if (!$this->fileStore instanceof \Omeka\File\Store\Local) {
            throw new MediaResolutionException('Missing PDF media: filename-backed PDF metadata cannot be checksum verified without the local Omeka file store.','missing',0,[],'pdf');
        }
        $sourceInfo=self::describePdfSourceUrl($identity);
        if (!$sourceInfo['valid']) throw new MediaResolutionException('Missing PDF media: filename fallback requires a validated embedded PDF URL.','missing',0,[],'pdf');
        $filenames=[];
        $urlPath=parse_url($sourceInfo['identity'],PHP_URL_PATH);
        $urlFilename=is_string($urlPath)?rawurldecode(basename($urlPath)):'';
        if (self::validPdfFilename($urlFilename)) $filenames[$urlFilename]=true;
        if (self::validPdfFilename($filenameHint)) $filenames[$filenameHint]=true;
        $mappedFiles=[];
        if ($expectedRemoteItemId!==null) {
            foreach ($this->remoteFiles($host,$expectedRemoteItemId) as $file) {
                $signals=[];
                if (is_string($file['original_filename']??null) && str_contains((string)$file['original_filename'],'://')) $signals[]=(string)$file['original_filename'];
                array_push($signals,...self::fileUrlValues($file['file_urls']['original']??null));
                foreach ($signals as $signal) {
                    $fileIdentity=self::describePdfSourceUrl($signal);
                    if ($fileIdentity['valid'] && $fileIdentity['identity']===$sourceInfo['identity']) {
                        $mappedFiles[(int)($file['id']??0)]=$file;
                        break;
                    }
                }
            }
            if (count($mappedFiles)>1) throw new MediaResolutionException('Ambiguous PDF media: multiple mapped Classic files match this embedded source URL.','ambiguous',0,[],'pdf');
            if ($mappedFiles) {
                $mappedFile=reset($mappedFiles);
                if (!in_array(strtolower((string)($mappedFile['mime_type']??'')),['application/pdf','application/x-pdf'],true)) {
                    throw new MediaResolutionException('Unsupported PDF media: the exact mapped Classic file does not have a PDF MIME type.','missing',0,[],'pdf');
                }
                $mappedFilename=$mappedFile['original_filename']??null;
                if (self::validPdfFilename($mappedFilename)) $filenames[$mappedFilename]=true;
            }
        }
        if (!$filenames) throw new MediaResolutionException('Missing PDF media: no safe filename metadata is available for fallback.','missing',0,[],'pdf');
        $filenameLookup=[];
        foreach (array_keys($filenames) as $filename) $filenameLookup[strtolower($filename)]=true;
        $filenameConditions=[];
        $filenameParams=[];
        foreach (array_keys($filenames) as $filename) {
            $filenameConditions[]='(LOWER(m.source) = LOWER(?) OR LOWER(SUBSTR(m.source, -LENGTH(?))) = LOWER(?))';
            array_push($filenameParams,$filename,'/'.$filename,'/'.$filename);
        }
        $rows=$this->db->fetchAllAssociative(
            'SELECT DISTINCT m.id AS media_id, m.item_id, m.source, m.media_type FROM media m INNER JOIN item i ON i.id = m.item_id INNER JOIN omekaimport_record r ON r.item_id = m.item_id WHERE LOWER(m.media_type) IN (?, ?) AND m.source IS NOT NULL AND r.endpoint IN (?, ?) AND r.remote_type = ? AND (? IS NULL OR r.remote_id = ?) AND (SELECT COUNT(DISTINCT mapped.remote_id) FROM omekaimport_record mapped INNER JOIN item mapped_item ON mapped_item.id = mapped.item_id WHERE mapped.item_id = m.item_id AND mapped.endpoint IN (?, ?) AND mapped.remote_type = ?) = 1 AND (SELECT COUNT(DISTINCT reverse_map.item_id) FROM omekaimport_record reverse_map INNER JOIN item reverse_item ON reverse_item.id = reverse_map.item_id WHERE reverse_map.endpoint IN (?, ?) AND reverse_map.remote_type = ? AND reverse_map.remote_id = r.remote_id) = 1 AND EXISTS (SELECT 1 FROM omekaimport_record owner_match INNER JOIN item owner_match_item ON owner_match_item.id = owner_match.item_id WHERE owner_match.endpoint IN (?, ?) AND owner_match.remote_type = ? AND owner_match.remote_id = r.remote_id AND owner_match.item_id = m.item_id) ORDER BY CASE WHEN ('.implode(' OR ',$filenameConditions).') THEN 0 ELSE 1 END, m.id LIMIT 9',
            [
                'application/pdf','application/x-pdf',$source.'/api',$source.'/api/','item',$expectedRemoteItemId,$expectedRemoteItemId,
                $source.'/api',$source.'/api/','item',$source.'/api',$source.'/api/','item',
                $source.'/api',$source.'/api/','item',
                ...$filenameParams,
            ]
        );
        $this->checkPdfFallbackBudget();
        if (!is_array($rows)) throw new \RuntimeException('PDF filename/checksum candidate metadata is invalid.');
        $candidates=[]; $filenameCandidates=[];
        foreach ($rows as $row) {
            if (!isset($row['media_id'],$row['item_id'],$row['source'],$row['media_type'])
                || !ctype_digit((string)$row['media_id']) || !ctype_digit((string)$row['item_id'])
                || (int)$row['media_id']<1 || (int)$row['item_id']<1
                || !in_array(strtolower((string)$row['media_type']),['application/pdf','application/x-pdf'],true)) {
                throw new \RuntimeException('PDF filename/checksum candidate metadata is invalid.');
            }
            $sourceValue=(string)$row['source'];
            $filename=null;
            if (self::validPdfFilename($sourceValue)) {
                $filename=$sourceValue;
            } elseif (preg_match('~^(?:https?:)?//~i',$sourceValue)) {
                $path=parse_url($sourceValue,PHP_URL_PATH);
                if (is_string($path)) {
                    $basename=rawurldecode(basename($path));
                    if (self::validPdfFilename($basename)) $filename=$basename;
                }
            }
            if ($filename===null) continue;
            $mediaId=(int)$row['media_id'];
            $itemId=(int)$row['item_id'];
            if (isset($candidates[$mediaId])) {
                throw new \RuntimeException('Ambiguous PDF media: duplicate local filename-backed candidates exist on the same item.');
            }
            $candidate=['media_id'=>$mediaId,'item_id'=>$itemId,'filename'=>$filename];
            $candidates[$mediaId]=$candidate;
            if (isset($filenameLookup[strtolower($filename)])) $filenameCandidates[$mediaId]=$candidate;
        }
        if ($filenameCandidates) {
            $candidates=$filenameCandidates;
        }
        if (!$candidates) {
            throw new MediaResolutionException('Missing PDF media: no local filename-backed PDF candidates are available.','missing',0,[],'pdf');
        }
        $identityCandidates=[];
        foreach ($candidates as $candidate) {
            $itemId=(int)$candidate['item_id'];
            $mappings=$this->db->fetchAllAssociative(
                'SELECT DISTINCT r.remote_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.item_id = ? AND r.endpoint IN (?, ?) AND r.remote_type = ?',
                [$itemId,$source.'/api',$source.'/api/','item']
            );
            $remoteIds=[];
            foreach ($mappings as $mapping) {
                if (isset($mapping['remote_id']) && ctype_digit((string)$mapping['remote_id'])) $remoteIds[(int)$mapping['remote_id']]=true;
            }
            if (count($remoteIds)!==1) continue;
            $remoteId=(int)array_key_first($remoteIds);
            if ($expectedRemoteItemId!==null && $remoteId!==$expectedRemoteItemId) continue;
            foreach ($this->remoteFiles($host,$remoteId) as $file) {
                $signals=[];
                if (is_string($file['original_filename']??null) && str_contains((string)$file['original_filename'],'://')) $signals[]=(string)$file['original_filename'];
                array_push($signals,...self::fileUrlValues($file['file_urls']['original']??null));
                foreach ($signals as $signal) {
                    $fileIdentity=self::describePdfSourceUrl($signal);
                    if ($fileIdentity['valid'] && $fileIdentity['identity']===$sourceInfo['identity']) {
                        $identityCandidates[$candidate['media_id']]=$candidate;
                        break;
                    }
                }
            }
        }
        if ($identityCandidates) $candidates=$identityCandidates;
        if (count($candidates)>8) {
            throw new \RuntimeException('PDF checksum fallback exceeded its local candidate limit.');
        }
        $matches=[];
        foreach ($candidates as $candidate) {
            $this->checkPdfFallbackBudget();
            $itemId=(int)$candidate['item_id'];
            $mediaId=(int)$candidate['media_id'];
            $filename=$candidate['filename'];
            $mappings=$this->db->fetchAllAssociative(
                'SELECT DISTINCT r.remote_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.item_id = ? AND r.endpoint IN (?, ?) AND r.remote_type = ?',
                [$itemId,$source.'/api',$source.'/api/','item']
            );
            $remoteIds=[];
            foreach ($mappings as $mapping) {
                if (!isset($mapping['remote_id']) || !ctype_digit((string)$mapping['remote_id']) || (int)$mapping['remote_id']<1 || (int)$mapping['remote_id']>2147483647) {
                    throw new \RuntimeException('PDF filename/checksum candidate has an invalid source mapping.');
                }
                $remoteIds[(int)$mapping['remote_id']]=true;
            }
            if (count($remoteIds)!==1) continue;
            $remoteId=(int)array_key_first($remoteIds);
            if ($expectedRemoteItemId!==null && $remoteId!==$expectedRemoteItemId) continue;
            $owners=$this->db->fetchAllAssociative(
                'SELECT DISTINCT r.item_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.endpoint IN (?, ?) AND r.remote_type = ? AND r.remote_id = ?',
                [$source.'/api',$source.'/api/','item',$remoteId]
            );
            if (count($owners)!==1 || !isset($owners[0]['item_id']) || (string)$owners[0]['item_id']!==(string)$itemId) {
                throw new \RuntimeException('PDF filename/checksum candidate has missing or ambiguous reverse item ownership.');
            }
            $files=$this->remoteFiles($host,$remoteId);
            $fileMatches=[];
            $identityMatches=[];
            foreach ($files as $file) {
                $exactIdentity=false;
                $signals=[];
                if (is_string($file['original_filename']??null) && str_contains((string)$file['original_filename'],'://')) $signals[]=(string)$file['original_filename'];
                array_push($signals,...self::fileUrlValues($file['file_urls']['original']??null));
                foreach ($signals as $signal) {
                    $fileIdentity=self::describePdfSourceUrl($signal);
                    if ($fileIdentity['valid'] && $fileIdentity['identity']===$sourceInfo['identity']) {
                        $exactIdentity=true;
                        break;
                    }
                }
                if ($requireUrlIdentity && $exactIdentity) {
                    $originals=[]; $invalid=false;
                    foreach (self::fileUrlValues($file['file_urls']['original']??null) as $url) {
                        $original=self::describePdfSourceUrl($url);
                        if (!$original['valid']) $invalid=true;
                        else $originals[$original['identity']]=true;
                    }
                    if ($invalid || count($originals)>1) {
                        throw new MediaResolutionException('Ambiguous PDF media: the Classic file has conflicting or invalid original URL identities.','ambiguous',$itemId,[$mediaId],'pdf');
                    }
                    if (!isset($originals[$sourceInfo['identity']])) continue;
                }
                if ($exactIdentity) $identityMatches[]=$file;
                elseif (!$requireUrlIdentity && ($file['original_filename']??null)===$filename) $fileMatches[]=$file;
            }
            if ($identityMatches) {
                $fileMatches=$identityMatches;
            }
            if (count($fileMatches)>1) continue;
            if (!$fileMatches) continue;
            $file=$fileMatches[0];
            $item=$this->api->read('items',$itemId)->getContent();
            if ((int)$item->id()!==$itemId || !is_iterable($item->media())) continue;
            $mediaMatches=[];
            foreach ($item->media() as $media) {
                if ((int)$media->id()!==$mediaId) continue;
                $mediaMatches[]=$media;
            }
            if (count($mediaMatches)!==1) continue;
            $media=$mediaMatches[0];
            try {
                $this->verifyChecksumCandidate($media,$file,['application/pdf','application/x-pdf'],'PDF',$itemId,$filename);
            } catch (\RuntimeException $e) {
                continue;
            }
            $evidenceValues=[
                $filename,$remoteId,(int)$file['id'],(int)$file['size'],
                strtolower($file['authentication']),$itemId,$mediaId,strtolower($media->sha256())
            ];
            if ($requireUrlIdentity) $evidenceValues[]=$sourceInfo['identity'];
            $evidence=hash('sha256',json_encode($evidenceValues,JSON_THROW_ON_ERROR));
            $matches[]=[
                'item'=>$item,
                'media'=>$media,
                'remote_item_id'=>$remoteId,
                'method'=>$requireUrlIdentity?'Exact Classic PDF URL and legacy MD5 with verified local SHA-256':'Verified Classic PDF original_filename, legacy MD5 and local SHA-256',
                'evidence_fingerprint'=>$evidence,
            ];
        }
        if (count($matches)>1) {
            throw new MediaResolutionException(
                'Ambiguous PDF media: multiple provenance-and-checksum-verified Classic PDF records exist.',
                'ambiguous',
                0,
                array_values(array_unique(array_map(fn($match)=>(int)$match['media']->id(),$matches))),
                'pdf'
            );
        }
        if (!$matches) {
            throw new MediaResolutionException(
                'Missing PDF media: no local PDF record is unambiguously verified by Classic parent, filename, MIME, size and checksums.',
                'missing',
                0,
                [],
                'pdf'
            );
        }
        return $matches[0];
    }
    private function resolvePdfBySource($host,$pdfUrl,$source,$viewerUrl=null,$expectedRemoteItemId=null,$fallbackFilename=null,$requireUrlIdentity=false)
    {
        $sourceInfo=self::describePdfSourceUrl($pdfUrl);
        if (!$sourceInfo['valid']) throw new MediaResolutionException('Missing PDF media: the embedded source is not a validated HTTPS PDF URL.','missing',0,[],'pdf');
        $viewerInfo=$viewerUrl===null?null:self::describePdfSourceUrl($viewerUrl);
        if ($viewerInfo!==null && !$viewerInfo['valid']) throw new MediaResolutionException('Missing PDF media: the viewer file source is not a validated HTTPS PDF URL.','missing',0,[],'pdf');
        $prefix=self::urlWithoutQuery($sourceInfo['identity']);
        $localCandidates=$this->db->fetchAllAssociative(
            'SELECT DISTINCT m.id AS media_id, m.item_id, m.source, m.media_type FROM media m INNER JOIN item i ON i.id = m.item_id WHERE LOWER(m.media_type) IN (?, ?) AND m.source IS NOT NULL AND LOWER(SUBSTR(m.source, 1, LENGTH(?))) = LOWER(?)',
            ['application/pdf','application/x-pdf',$prefix,$prefix]
        );
        $candidates=[];
        foreach ($localCandidates as $candidate) {
            $localSource=self::describePdfSourceUrl((string)($candidate['source']??''));
            if (!isset($candidate['media_id'],$candidate['item_id'],$candidate['source'],$candidate['media_type'])
                || !is_numeric($candidate['media_id']) || !is_numeric($candidate['item_id'])
                || !in_array(strtolower((string)$candidate['media_type']),['application/pdf','application/x-pdf'],true)
                || !$localSource['valid'] || $localSource['identity']!==$sourceInfo['identity']) continue;
            $candidates[(int)$candidate['media_id']]=$candidate;
        }
        if (count($candidates)>1) {
            $localIds=array_values(array_unique(array_map(fn($candidate)=>(int)$candidate['item_id'],$candidates)));
            throw new MediaResolutionException('Ambiguous PDF media: multiple existing local PDF sources exactly match this embed URL.','ambiguous',count($localIds)===1?$localIds[0]:0,array_keys($candidates),'pdf');
        }
        if (!$candidates) {
            if ($viewerInfo===null) {
                try {
                    return $this->resolvePdfByFilenameAndChecksum($host,$source,$sourceInfo['identity'],$expectedRemoteItemId,$fallbackFilename,$requireUrlIdentity);
                } catch (MediaResolutionException $e) {
                    if ($e->status==='missing' && $e->mediaType==='pdf') {
                        // Continue to the existing filename/object fallback below when it is applicable.
                        if (!($fallbackFilename!==null && self::validPdfFilename($fallbackFilename))) throw $e;
                    } else {
                        throw $e;
                    }
                }
            }
            if ($viewerInfo===null && $expectedRemoteItemId===null && self::validPdfFilename($fallbackFilename)) {
                return $this->resolvePdfByChecksum($host,$sourceInfo['identity'],$source,$fallbackFilename);
            }
            throw new MediaResolutionException('Missing PDF media: no existing local PDF source exactly matches this embed URL.','missing',0,[],'pdf');
        }
        $candidate=reset($candidates);
        $localItemId=(int)$candidate['item_id'];
        $mappings=$this->db->fetchAllAssociative(
            'SELECT DISTINCT r.remote_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.item_id = ? AND r.endpoint IN (?, ?) AND r.remote_type = ?',
            [$localItemId,$source.'/api',$source.'/api/','item']
        );
        $remoteIds=[];
        foreach ($mappings as $mapping) {
            $remoteId=$mapping['remote_id']??null;
            if (is_numeric($remoteId) && (int)$remoteId>0) $remoteIds[(int)$remoteId]=true;
        }
        if (count($remoteIds)>1) throw new MediaResolutionException('Ambiguous PDF media: the local item has multiple Classic Importer mappings for this source endpoint.','ambiguous',$localItemId,[array_key_first($candidates)],'pdf');
        if (!$remoteIds) throw new MediaResolutionException('Missing PDF media: the exact local PDF source has no Classic Importer mapping for the selected source endpoint.','missing',$localItemId,[array_key_first($candidates)],'pdf');
        $remoteItemId=(int)array_key_first($remoteIds);
        if ($expectedRemoteItemId!==null && $remoteItemId!==(int)$expectedRemoteItemId) throw new MediaResolutionException('Contradictory PDF media: the linked original item differs from the historical source mapping.','missing',$localItemId,[(int)$candidate['media_id']],'pdf');
        $item=$this->api->read('items',$localItemId)->getContent();
        if ((int)$item->id()!==$localItemId) throw new \RuntimeException('Mapped local item did not resolve to the expected item.');
        $mediaMatches=[];
        $itemMedia=$item->media();
        if (!is_iterable($itemMedia)) throw new \RuntimeException('Local item media collection is unavailable.');
        foreach (is_array($itemMedia)?$itemMedia:iterator_to_array($itemMedia) as $localMedia) {
            if (!method_exists($localMedia,'id') || (int)$localMedia->id()!==(int)$candidate['media_id']) continue;
            if (!method_exists($localMedia,'item') || !method_exists($localMedia,'source') || !method_exists($localMedia,'mediaType')) throw new \RuntimeException('Local PDF media ownership or metadata cannot be verified.');
            $owner=$localMedia->item();
            if (!$owner || (int)$owner->id()!==$localItemId) throw new \RuntimeException('Local PDF media ownership does not match the mapped item.');
            $localSource=self::describePdfSourceUrl((string)$localMedia->source());
            if (!in_array(strtolower((string)$localMedia->mediaType()),['application/pdf','application/x-pdf'],true)
                || !$localSource['valid'] || $localSource['identity']!==$sourceInfo['identity']) {
                throw new \RuntimeException('Local PDF media metadata does not match the exact embedded source URL.');
            }
            $mediaMatches[]=$localMedia;
        }
        if (count($mediaMatches)!==1) throw new \RuntimeException('The exact local PDF media could not be verified on its mapped item.');
        try {
            $remoteFiles=$this->remoteFiles($host,$remoteItemId);
        } catch (SourceRateLimitException $e) { throw $e;
        } catch (RemoteFileOwnershipException $e) {
            throw new MediaResolutionException('Missing PDF media: the Classic Files API returned a file associated with a different mapped item.','missing',$localItemId,[(int)$candidate['media_id']],'pdf');
        } catch (\RuntimeException|\JsonException $e) {
            throw new MediaResolutionException('Missing PDF media: Classic Files API metadata is unavailable for the selected source item.','missing',$localItemId,[(int)$candidate['media_id']],'pdf');
        }
        if ($viewerInfo!==null) {
            $historicalMatches=[]; $viewerMatches=[]; $viewerIdentities=[]; $invalidOriginals=[];
            foreach ($remoteFiles as $index=>$remoteFile) {
                $historical=self::describePdfSourceUrl($remoteFile['original_filename']??null);
                if ($historical['valid'] && $historical['identity']===$sourceInfo['identity']) $historicalMatches[]=$index;
                foreach (self::fileUrlValues($remoteFile['file_urls']['original']??null) as $url) {
                    $current=self::describePdfSourceUrl($url);
                    if ($current['valid']) $viewerIdentities[$index][$current['identity']]=true;
                    else $invalidOriginals[$index]=true;
                }
                if (isset($viewerIdentities[$index][$viewerInfo['identity']])) $viewerMatches[]=$index;
            }
            if (count($historicalMatches)>1 || count($viewerMatches)>1) throw new MediaResolutionException('Ambiguous PDF media: multiple Classic files match a viewer or historical identity.','ambiguous',$localItemId,[(int)$candidate['media_id']],'pdf');
            if (count($historicalMatches)!==1 || count($viewerMatches)!==1 || $historicalMatches[0]!==$viewerMatches[0]) throw new MediaResolutionException('Contradictory or missing PDF media: the viewer and historical title do not identify the same Classic file.','missing',$localItemId,[(int)$candidate['media_id']],'pdf');
            if (isset($invalidOriginals[$viewerMatches[0]]) || count($viewerIdentities[$viewerMatches[0]])!==1) throw new MediaResolutionException('Ambiguous PDF media: the Classic file has conflicting or invalid original URL identities.','ambiguous',$localItemId,[(int)$candidate['media_id']],'pdf');
            $remoteFile=$remoteFiles[$historicalMatches[0]];
            if (!in_array(strtolower((string)($remoteFile['mime_type']??'')),['application/pdf','application/x-pdf'],true)) throw new MediaResolutionException('Unsupported PDF media: the matching Classic file does not have a PDF MIME type.','missing',$localItemId,[(int)$candidate['media_id']],'pdf');
            return ['media'=>$mediaMatches[0],'item'=>$item,'remote_item_id'=>$remoteItemId,'method'=>'Exact historical title and viewer URL match via Classic original_filename and file_urls.original'];
        }
        $matched=[];
        foreach ($remoteFiles as $remoteFile) {
            $signals=[];
            $originalFilename=$remoteFile['original_filename']??null;
            if (is_string($originalFilename) && str_contains($originalFilename,'://')) $signals[]=['kind'=>'original_filename','value'=>$originalFilename];
            foreach (self::fileUrlValues($remoteFile['file_urls']['original']??null) as $url) $signals[]=['kind'=>'file_urls.original','value'=>$url];
            foreach ($signals as $signal) {
                $identity=self::describePdfSourceUrl($signal['value']);
                if ($identity['valid'] && $identity['identity']===$sourceInfo['identity']) {
                    $matched[(int)$remoteFile['id']]['file']=$remoteFile;
                    $matched[(int)$remoteFile['id']]['signals'][$signal['kind']]=true;
                }
            }
        }
        if (count($matched)>1) throw new MediaResolutionException('Ambiguous PDF media: multiple Classic files exactly match the embedded source URL.','ambiguous',$localItemId,[(int)$candidate['media_id']],'pdf');
        if (!$matched) throw new MediaResolutionException('Missing PDF media: no Classic file metadata exactly matches this PDF source URL.','missing',$localItemId,[(int)$candidate['media_id']],'pdf');
        $remoteMatch=reset($matched);
        $remoteFile=$remoteMatch['file'];
        if (!in_array(strtolower((string)($remoteFile['mime_type']??'')),['application/pdf','application/x-pdf'],true)) {
            throw new MediaResolutionException('Unsupported PDF media: the matching Classic file does not have a PDF MIME type.','missing',$localItemId,[(int)$candidate['media_id']],'pdf');
        }
        $signalNames=implode(' and ',array_keys($remoteMatch['signals']));
        return [
            'media'=>$mediaMatches[0],
            'item'=>$item,
            'remote_item_id'=>$remoteItemId,
            'method'=>'Exact embedded PDF URL match via Classic '.$signalNames,
        ];
    }
    private static function validPdfFilename($filename): bool
    {
        return is_string($filename) && strlen($filename)<=255 && preg_match('~^[^/\\\\\x00-\x1f\x7f?:#]+\.pdf$~iD',$filename)===1 && trim($filename)===$filename;
    }
    private function checkPdfFallbackBudget(): void
    {
        if ($this->pdfFallbackStarted===null) $this->pdfFallbackStarted=hrtime(true);
        if (hrtime(true)-$this->pdfFallbackStarted>=30000000000) throw new \RuntimeException('PDF checksum fallback exceeded its 30-second execution budget.');
    }
    private function pdfFallbackRequestBudget(): int
    {
        $this->checkPdfFallbackBudget();
        if (++$this->pdfFallbackRequests>8) throw new \RuntimeException('PDF checksum fallback exceeded its source request budget.');
        return max(1,(int)floor((30000000000-(hrtime(true)-$this->pdfFallbackStarted))/1000000));
    }
    private function resolvePdfByChecksum($host,$identity,$source,$filename)
    {
        $this->checkPdfFallbackBudget();
        if (!$this->fileStore instanceof \Omeka\File\Store\Local) throw new \RuntimeException('PDF checksum fallback requires the local Omeka file store.');
        $sourceInfo=self::describePdfSourceUrl($identity);
        if (!$sourceInfo['valid'] || !self::validPdfFilename($filename)) {
            throw new MediaResolutionException('Missing PDF media: checksum fallback requires a validated embedded URL and filename.','missing',0,[],'pdf');
        }
        $rows=$this->db->fetchAllAssociative(
            'SELECT DISTINCT m.id AS media_id, m.item_id, m.source, m.media_type FROM media m INNER JOIN item i ON i.id = m.item_id INNER JOIN omekaimport_record r ON r.item_id = m.item_id WHERE m.source = ? AND LOWER(m.media_type) IN (?, ?) AND r.endpoint IN (?, ?) AND r.remote_type = ? AND (SELECT COUNT(DISTINCT mapped.remote_id) FROM omekaimport_record mapped INNER JOIN item mapped_item ON mapped_item.id = mapped.item_id WHERE mapped.item_id = m.item_id AND mapped.endpoint IN (?, ?) AND mapped.remote_type = ?) = 1 AND (SELECT COUNT(DISTINCT reverse_map.item_id) FROM omekaimport_record reverse_map INNER JOIN item reverse_item ON reverse_item.id = reverse_map.item_id WHERE reverse_map.endpoint IN (?, ?) AND reverse_map.remote_type = ? AND reverse_map.remote_id = r.remote_id) = 1 AND EXISTS (SELECT 1 FROM omekaimport_record owner_match INNER JOIN item owner_match_item ON owner_match_item.id = owner_match.item_id WHERE owner_match.endpoint IN (?, ?) AND owner_match.remote_type = ? AND owner_match.remote_id = r.remote_id AND owner_match.item_id = m.item_id) ORDER BY m.id LIMIT 9',
            [
                $filename,'application/pdf','application/x-pdf',$source.'/api',$source.'/api/','item',
                $source.'/api',$source.'/api/','item',$source.'/api',$source.'/api/','item',
                $source.'/api',$source.'/api/','item',
            ]
        );
        $this->checkPdfFallbackBudget();
        if (!is_array($rows) || count($rows)>8) throw new \RuntimeException(is_array($rows)?'PDF checksum fallback exceeded its local candidate limit.':'PDF checksum fallback returned invalid candidate metadata.');
        $candidates=[]; $items=[];
        foreach ($rows as $row) {
            if (!isset($row['media_id'],$row['item_id'],$row['source'],$row['media_type']) || !ctype_digit((string)$row['media_id']) || !ctype_digit((string)$row['item_id'])
                || (int)$row['media_id']<1 || (int)$row['item_id']<1 || $row['source']!==$filename || !in_array(strtolower($row['media_type']),['application/pdf','application/x-pdf'],true)) {
                throw new \RuntimeException('PDF checksum candidate metadata is invalid or ambiguous.');
            }
            $itemId=(int)$row['item_id']; $mediaId=(int)$row['media_id'];
            if (isset($items[$itemId]) || isset($candidates[$mediaId])) throw new \RuntimeException('Ambiguous PDF media: duplicate local filenames on the same item.');
            $items[$itemId]=true; $candidates[$mediaId]=$row;
        }
        if (!$candidates) throw new MediaResolutionException('Missing PDF media: no local filename candidate was found.','missing',0,[],'pdf');
        $matches=[];
        $this->pdfFallbackActive=true;
        try {
            foreach ($candidates as $mediaId=>$candidate) {
                $this->checkPdfFallbackBudget();
                $itemId=(int)$candidate['item_id'];
                $mappings=$this->db->fetchAllAssociative(
                    'SELECT DISTINCT r.remote_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.item_id = ? AND r.endpoint IN (?, ?) AND r.remote_type = ?',
                    [$itemId,$source.'/api',$source.'/api/','item']
                );
                $ids=[];
                foreach ($mappings as $mapping) {
                    if (!isset($mapping['remote_id']) || !ctype_digit((string)$mapping['remote_id']) || (int)$mapping['remote_id']<1 || (int)$mapping['remote_id']>2147483647) throw new \RuntimeException('Invalid PDF candidate source mapping.');
                    $ids[(int)$mapping['remote_id']]=true;
                }
                if (count($ids)!==1) throw new \RuntimeException('PDF checksum candidate has missing or ambiguous source-specific item mappings.');
                $remoteId=(int)array_key_first($ids);
                $owners=$this->db->fetchAllAssociative(
                    'SELECT DISTINCT r.item_id FROM omekaimport_record r INNER JOIN item i ON i.id = r.item_id WHERE r.endpoint IN (?, ?) AND r.remote_type = ? AND r.remote_id = ?',
                    [$source.'/api',$source.'/api/','item',$remoteId]
                );
                if (count($owners)!==1 || !isset($owners[0]['item_id']) || !ctype_digit((string)$owners[0]['item_id']) || (int)$owners[0]['item_id']!==$itemId) throw new \RuntimeException('PDF checksum candidate has a missing or ambiguous reverse item mapping.');
                $files=$this->remoteFiles($host,$remoteId);
                $this->checkPdfFallbackBudget();
                $urlMatches=[]; $filenameCount=0;
                foreach ($files as $file) {
                    if (($file['original_filename']??null)===$filename) ++$filenameCount;
                    $identities=[]; $invalid=false;
                    foreach (self::fileUrlValues($file['file_urls']['original']??null) as $url) {
                        $info=self::describePdfSourceUrl($url);
                        if (!$info['valid']) $invalid=true; else $identities[$info['identity']]=true;
                    }
                    if (isset($identities[$identity])) {
                        if ($invalid || count($identities)!==1) throw new \RuntimeException('PDF checksum candidate has ambiguous Classic original URLs.');
                        $urlMatches[]=$file;
                    }
                }
                if (count($urlMatches)>1) throw new \RuntimeException('Ambiguous PDF media: multiple Classic files match the embedded URL.');
                if (!$urlMatches) continue;
                $file=$urlMatches[0];
                if ($filenameCount!==1 || ($file['original_filename']??null)!==$filename) throw new \RuntimeException('PDF checksum candidate has missing or ambiguous Classic filenames.');
                $item=$this->api->read('items',$itemId)->getContent();
                if ((int)$item->id()!==$itemId || !is_iterable($item->media())) throw new \RuntimeException('PDF checksum candidate item ownership cannot be verified.');
                $found=[];
                foreach ($item->media() as $media) if ((int)$media->id()===$mediaId) $found[]=$media;
                if (count($found)!==1) throw new \RuntimeException('PDF checksum candidate is missing or ambiguous on its mapped item.');
                $media=$found[0];
                $this->verifyChecksumCandidate($media,$file,['application/pdf','application/x-pdf'],'PDF',$itemId,$filename);
                $evidence=hash('sha256',json_encode([$identity,$remoteId,(int)$file['id'],$filename,(int)$file['size'],strtolower($file['authentication']),(int)$media->id(),strtolower($media->sha256())],JSON_THROW_ON_ERROR));
                $matches[]=['item'=>$item,'media'=>$media,'remote_item_id'=>$remoteId,'method'=>'Exact Classic PDF URL and legacy MD5 with verified local SHA-256','evidence_fingerprint'=>$evidence];
            }
        } finally {
            $this->pdfFallbackActive=false;
        }
        if (count($matches)!==1) throw new MediaResolutionException(count($matches)>1?'Ambiguous PDF media: multiple checksum-verified candidates.':'Missing PDF media: no checksum-verified candidate.',count($matches)>1?'ambiguous':'missing',0,array_keys($candidates),'pdf');
        return $matches[0];
    }
    private static function validImageFilename($filename,string $mime): bool
    {
        $extensions=[
            'image/jpeg'=>'(?:jpe?g|jpe)',
            'image/png'=>'png',
            'image/gif'=>'gif',
            'image/webp'=>'webp',
        ];
        $extension=$extensions[$mime]??($mime===''?'(?:jpe?g|jpe|png|gif|webp)':null);
        return is_string($filename) && $extension!==null && strlen($filename)<=255
            && trim($filename)===$filename && preg_match('//u',$filename)===1
            && preg_match('~[/\\\\]|\p{Cc}~u',$filename)!==1
            && preg_match('~\.'.$extension.'$~iuD',$filename)===1;
    }
    private function verifyChecksumCandidate($media,array $file,array $allowedMimes,string $kind,int $itemId,string $filename,array $allowedSources=[]): void
    {
        if (!$this->fileStore instanceof \Omeka\File\Store\Local) throw new \RuntimeException($kind.' checksum fallback requires the local Omeka file store.');
        if (!in_array(strtolower((string)($file['mime_type']??'')),$allowedMimes,true)
            || ($file['stored']??null)!==true || !isset($file['size']) || (!is_int($file['size']) && !is_string($file['size'])) || !ctype_digit((string)$file['size'])
            || (int)$file['size']<1 || (int)$file['size']>33554432
            || !is_string($file['authentication']??null) || !preg_match('~^[a-f0-9]{32}$~iD',$file['authentication'])) {
            throw new \RuntimeException($kind.' checksum candidate has missing, unsupported or oversized Classic metadata.');
        }
        foreach (['item','source','mediaType','hasOriginal','size','sha256','filename'] as $method) {
            if (!method_exists($media,$method)) throw new \RuntimeException($kind.' checksum candidate local metadata cannot be verified.');
        }
        if (!$media->item() || (int)$media->item()->id()!==$itemId
            || ($media->source()!==$filename && !in_array($media->source(),$allowedSources,true))
            || !in_array(strtolower((string)$media->mediaType()),$allowedMimes,true)
            || !$media->hasOriginal() || (string)$media->size()!==(string)$file['size']
            || !is_string($media->sha256()) || !preg_match('~^[a-f0-9]{64}$~iD',$media->sha256())) {
            throw new \RuntimeException($kind.' checksum candidate has invalid local ownership, MIME, size or SHA-256 metadata.');
        }
        $this->verifyChecksumFile($media,(int)$file['size'],$file['authentication'],$kind);
    }
    private function checkChecksumFileBudget(string $kind): void
    {
        if ($kind==='PDF') $this->checkPdfFallbackBudget();
        elseif ($this->imageChecksumElapsed+hrtime(true)-$this->imageChecksumStarted>=30000000000) throw new \RuntimeException('Image checksum fallback exceeded its 30-second execution budget.');
        $this->checkMapDeadline();
    }
    private function verifyChecksumFile($media,int $expectedSize,string $expectedMd5,string $kind): void
    {
        $filename=$media->filename();
        if (!is_string($filename) || !preg_match('~^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9]+)?$~D',$filename)) throw new \RuntimeException($kind.' storage filename is invalid.');
        $root=realpath($this->fileStore->getLocalPath('original'));
        $path=$this->fileStore->getLocalPath('original/'.$filename);
        $real=realpath($path);
        if ($root===false || $real===false || is_link($path) || dirname($real)!==$root) throw new \RuntimeException($kind.' original file is missing or outside the local file store.');
        $handle=@fopen($real,'rb');
        if ($handle===false) throw new \RuntimeException($kind.' original file cannot be opened.');
        try {
            $before=fstat($handle);
            if (!$before || ($before['mode'] & 0170000)!==0100000 || $before['size']!==$expectedSize) throw new \RuntimeException($kind.' original file size or type is invalid.');
            $md5=hash_init('md5'); $sha=hash_init('sha256'); $bytes=0;
            while (!feof($handle)) {
                $this->checkChecksumFileBudget($kind);
                $chunk=fread($handle,65536);
                if ($chunk===false || ($chunk==='' && !feof($handle))) throw new \RuntimeException($kind.' original file could not be read completely.');
                $length=strlen($chunk); $bytes+=$length; $this->pdfFallbackBytes+=$length;
                if ($bytes>$expectedSize || $this->pdfFallbackBytes>134217728) throw new \RuntimeException($kind.' checksum fallback exceeded its file read budget.');
                hash_update($md5,$chunk); hash_update($sha,$chunk);
            }
            $after=fstat($handle);
            clearstatcache(true,$real);
            $current=@stat($real);
            if (!$after || !$current || $bytes!==$expectedSize || $after['size']!==$before['size'] || $after['mtime']!==$before['mtime'] || $after['ino']!==$before['ino']
                || $current['ino']!==$after['ino'] || $current['dev']!==$after['dev'] || $current['size']!==$after['size'] || is_link($path)) {
                throw new \RuntimeException($kind.' original file changed during checksum verification.');
            }
            if (!hash_equals(strtolower($expectedMd5),hash_final($md5)) || !hash_equals(strtolower($media->sha256()),hash_final($sha))) throw new \RuntimeException($kind.' original file checksum verification failed.');
            $this->checkChecksumFileBudget($kind);
        } finally {
            fclose($handle);
        }
    }
    private function remoteFiles($host,$remoteItemId)
    {
        $this->checkMapDeadline();
        $cacheKey=$host.':'.$remoteItemId;
        if (array_key_exists($cacheKey,$this->mediaMetadataCache)) return $this->mediaMetadataCache[$cacheKey];
        $files=[]; $perPage=50; $maxPages=20;
        for ($page=1;$page<=$maxPages;++$page) {
            if ($this->mapRequestBudgetActive && $this->fileApiRequests>=128) throw new MapRequestLimitException('Map operation Classic Files API request limit exceeded.');
            $this->checkMapDeadline();
            ++$this->fileApiRequests;
            $path='/api/files?item='.$remoteItemId.'&page='.$page.'&per_page='.$perPage;
            $records=$this->fileApiPage($host,$path);
            if (!is_array($records)) throw new \RuntimeException('Classic Files API returned an invalid response.');
            $expectedIndex=0;
            foreach ($records as $key=>$_) if ($key!==$expectedIndex++) throw new \RuntimeException('Classic Files API returned an invalid response.');
            foreach ($records as $record) {
                if (!is_array($record) || !isset($record['id']) || !is_numeric($record['id']) || (int)$record['id']<1 || self::remoteFileItemId($record['item']??null)!==$remoteItemId) {
                    throw new RemoteFileOwnershipException('Classic Files API returned a file with an invalid parent item.');
                }
                $files[]=$record;
            }
            if (count($records)<$perPage) { $this->mediaMetadataCache[$cacheKey]=$files; return $files; }
        }
        throw new \RuntimeException('Classic Files API pagination limit exceeded.');
    }
    private function checkMapDeadline(): void
    {
        if ($this->mapRequestBudgetActive && $this->mapDeadline!==null && microtime(true)>$this->mapDeadline) {
            throw new MapRequestLimitException('Map operation time limit exceeded.');
        }
    }
    protected function fileApiPage($host,$path)
    {
        $response=$this->sourceFetch($host,$path);
        $records=json_decode($response['body'],true,512,JSON_THROW_ON_ERROR);
        if (!is_array($records)) throw new \RuntimeException('Classic Files API returned invalid JSON.');
        return $records;
    }
    private static function remoteFileItemId($item)
    {
        if (is_array($item)) $item=$item['id']??null;
        elseif (is_object($item)) $item=$item->id??null;
        return is_numeric($item)?(int)$item:null;
    }
    private static function fileUrlValues($urls)
    {
        if (is_string($urls) && $urls!=='') return [$urls];
        if (is_object($urls)) $urls=(array)$urls;
        if (!is_array($urls)) return [];
        $values=[];
        $walk=function($value) use (&$walk,&$values) {
            if (is_string($value) && $value!=='') $values[]=$value;
            elseif (is_array($value) || is_object($value)) foreach ($value as $nested) $walk($nested);
        };
        $walk($urls);
        return $values;
    }
    private static function mediaUrlIdentity($url,$defaultHost)
    {
        if (!is_string($url) || $url==='' || strlen($url)>4096) return null;
        $parts=parse_url($url);
        if ($parts===false || isset($parts['user']) || isset($parts['pass'])) return null;
        if (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']),['http','https'],true)) return null;
        $host=strtolower($parts['host']??$defaultHost);
        if (!preg_match('~^[a-z0-9][a-z0-9.-]*$~D',$host)) return null;
        if (isset($parts['port']) && !in_array($parts['port'],[80,443],true)) $host.=':'.$parts['port'];
        $path=$parts['path']??'';
        if ($path==='' || $path[0]!=='/') $path='/'.$path;
        $query=self::mediaQueryIdentity($parts['query']??'');
        $scheme=strtolower($parts['scheme']??'https');
        return $scheme.'://'.$host.$path.($query!==''?'?'.$query:'');
    }
    private static function mediaQueryIdentity($query)
    {
        if ($query==='') return '';
        $pairs=[];
        // Ignore common signing credentials but retain meaningful image transforms.
        foreach (explode('&',$query) as $pair) {
            if ($pair==='') continue;
            [$key,$value]=array_pad(explode('=',$pair,2),2,'');
            $keyName=strtolower(rawurldecode(str_replace('+',' ',$key)));
            if (in_array($keyName,['signature','sig','token','access_token','api_key','auth','authorization','expires','expiry','policy','key-pair-id','awsaccesskeyid','googleaccessid','se','sp','sv','sr','st','sip','spr','skoid','sktid','skt','ske','sks','skv'],true)
                || preg_match('~^(?:x-amz-|x-goog-|x-ms-)~',$keyName)) continue;
            $pairs[]=rawurlencode($keyName).'='.rawurlencode(rawurldecode(str_replace('+',' ',$value)));
        }
        sort($pairs,SORT_STRING);
        return implode('&',$pairs);
    }
    private static function sourceMatchesFilename($source,$filename,$host)
    {
        if (!is_string($source) || $source==='' || !is_string($filename) || $filename==='') return false;
        if (!str_contains($filename,'/') && !str_contains($filename,'\\')) {
            if (!str_contains($source,'/') && !str_contains($source,'\\') && !preg_match('~^[a-z][a-z0-9+.-]*://~i',$source)) {
                return rawurldecode($source)===rawurldecode($filename);
            }
            $sourcePath=parse_url($source,PHP_URL_PATH);
            return is_string($sourcePath) && rawurldecode(basename($sourcePath))===rawurldecode($filename);
        }
        $parts=parse_url($filename);
        if ($parts===false) return false;
        if (isset($parts['scheme']) || isset($parts['host']) || str_starts_with($filename,'/') || str_contains($filename,'/')) {
            return self::mediaUrlIdentity($source,$host)!==null && self::mediaUrlIdentity($source,$host)===self::mediaUrlIdentity($filename,$host);
        }
        return false;
    }
    private static function urlWithoutQuery($url)
    {
        if (!is_string($url) || $url==='') return '';
        $parts=parse_url($url);
        if ($parts===false || isset($parts['user']) || isset($parts['pass'])) return '';
        $result='';
        if (isset($parts['scheme'])) $result.=$parts['scheme'].':';
        if (isset($parts['host'])) $result.='//'.$parts['host'].(isset($parts['port'])?':'.$parts['port']:'');
        elseif (isset($parts['scheme'])) $result.='//';
        return $result.($parts['path']??'');
    }
    private static function diagnosticQuery(array $parts): string
    {
        $host=strtolower((string)($parts['host']??''));
        $path=(string)($parts['path']??'');
        $youtubeHost=in_array($host,['youtube.com','www.youtube.com','m.youtube.com','youtu.be'],true);
        $youtubePath=$host==='youtu.be'
            ? preg_match('~^/[A-Za-z0-9_-]+/?$~D',$path)===1
            : in_array($path,['/watch','/playlist'],true)
                || preg_match('~^/(?:shorts|embed|live)/[A-Za-z0-9_-]+/?$~D',$path)===1;
        if (!$youtubeHost || !$youtubePath || isset($parts['port']) && (int)$parts['port']!==443) return '';
        $allowed=['v','t','start','end','list','index','start_radio','rv','playlist','time_continue'];
        $pairs=[]; $seen=[];
        foreach (explode('&',(string)($parts['query']??'')) as $pair) {
            if ($pair==='' || strlen($pair)>1024) continue;
            [$key,$value]=array_pad(explode('=',$pair,2),2,'');
            $name=strtolower(rawurldecode(str_replace('+',' ',$key)));
            $decodedValue=rawurldecode(str_replace('+',' ',$value));
            if (!in_array($name,$allowed,true) || isset($seen[$name])
                || strlen($decodedValue)>256 || preg_match('~[\x00-\x1f\x7f]~',$decodedValue)) continue;
            $seen[$name]=true;
            $pairs[]=$pair;
        }
        return implode('&',$pairs);
    }
    private static function diagnosticUrl($url)
    {
        if (!is_string($url) || $url==='') return '';
        $parts=parse_url($url);
        if ($parts===false || isset($parts['user']) || isset($parts['pass'])) return '[URL redacted]';
        $result='';
        if (isset($parts['scheme'])) $result.=$parts['scheme'].':';
        if (isset($parts['host'])) $result.='//'.$parts['host'].(isset($parts['port'])?':'.$parts['port']:'');
        elseif (isset($parts['scheme'])) $result.='//';
        $query=self::diagnosticQuery($parts);
        return $result.($parts['path']??'').($query!==''?'?'.$query:'');
    }
    private static function diagnosticHtml($html)
    {
        $doc=new \DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8"><div>'.$html.'</div>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
        $xp=new \DOMXPath($doc);
        $urlAttributes=['href','src','action','formaction','poster','cite','data','longdesc','xlink:href','background'];
        foreach ($xp->query('//*') as $node) {
            foreach ($urlAttributes as $attribute) {
                if ($node->hasAttribute($attribute)) $node->setAttribute($attribute,self::diagnosticUrl($node->getAttribute($attribute)));
            }
            if ($node->hasAttribute('srcset')) $node->removeAttribute('srcset');
            if ($node->hasAttribute('style') && preg_match('~url\s*\(~i',$node->getAttribute('style'))) $node->removeAttribute('style');
        }
        $root=$xp->query('//body/div')->item(0);
        if (!$root) return '';
        $result='';
        foreach ($root->childNodes as $child) $result.=$doc->saveHTML($child);
        return $result;
    }
    private static function diagnosticBlocks(array $blocks): array
    {
        foreach ($blocks as &$block) {
            if (($block['o:layout']??null)==='html') $block['diagnostic_html']=self::diagnosticHtml((string)($block['o:data']['html']??''));
            if (isset($block['o:attachment'])) {
                foreach ($block['o:attachment'] as &$attachment) {
                    $attachment['diagnostic_caption']=self::diagnosticHtml((string)($attachment['o:caption']??''));
                }
                unset($attachment);
            }
        }
        unset($block);
        return $blocks;
    }
    private static function urlWithoutSignedQuery($url)
    {
        if (!is_string($url) || $url==='') return '';
        $parts=parse_url($url);
        if ($parts===false || isset($parts['user']) || isset($parts['pass'])) return '';
        $result='';
        if (isset($parts['scheme'])) $result.=$parts['scheme'].':';
        if (isset($parts['host'])) $result.='//'.$parts['host'].(isset($parts['port'])?':'.$parts['port']:'');
        elseif (isset($parts['scheme'])) $result.='//';
        $query=self::mediaQueryIdentity($parts['query']??'');
        return $result.($parts['path']??'').($query!==''?'?'.$query:'');
    }
    private function gridBlock(array $block, int $span, string $position='auto'): array
    {
        $block['o:layout_data']=['grid_column_position'=>$position,'grid_column_span'=>(string)$span];
        return $block;
    }
    private function blockDiagnostic(int $blockNumber,array $block,string $reason): string
    {
        $types=[];
        foreach ($block['attachments']??[] as $attachment) $types[]=(string)($attachment['type']??'image');
        foreach ($block['embeds']??[] as $embed) {
            $type=(string)($embed['type']??'external embed');
            $types[]=$type==='unsupported'?'unsupported external embed':$type.' embed';
        }
        foreach ($block['unsupported_media']??[] as $media) $types[]=(string)($media['type']??'unsupported media');
        if (!empty($block['images'])) $types[]='image';
        if (preg_match('~(?:^|\s)layout-geolocation-map(?:\s|$)~',(string)($block['layout']??''))) $types[]='interactive map markers';
        $types=array_values(array_unique($types));
        $layout=trim((string)($block['layout']??'')) ?: '(no layout class)';
        return 'Block '.$blockNumber.' (layout "'.$layout.'"; attachment types: '.($types?implode(', ',$types):'none detected').'): '.$reason;
    }
    private function validateMapContainerStructure(\DOMNode $block): void
    {
        $xp=new \DOMXPath($block->ownerDocument);
        $containers=$xp->query('.//*[contains(concat(" ",normalize-space(@class)," ")," geolocation-map ") or contains(concat(" ",normalize-space(@class)," ")," leaflet-container ")]',$block);
        if ($containers->length!==1 || $containers->item(0)->parentNode!==$block || $block->getElementsByTagName('script')->length!==1) {
            throw new \RuntimeException('Map block has an unsupported container or script structure.');
        }
        $container=$containers->item(0);
        foreach ($container->childNodes as $child) {
            if (!($child instanceof \DOMText) || trim($child->nodeValue)!=='') throw new \RuntimeException('Map container contains unsupported content.');
        }
        foreach ($block->childNodes as $child) {
            if ($child===$container) break;
            if ($child instanceof \DOMElement && strtolower($child->tagName)==='script') continue;
            if ($child instanceof \DOMText && trim($child->nodeValue)==='') continue;
            throw new \RuntimeException('Content preceding the map container cannot be reordered safely.');
        }
    }
    private function parseMapLocations(\DOMNode $block,string $host): array
    {
        $assignments=[];
        foreach ($block->getElementsByTagName('script') as $script) {
            $source=(string)$script->textContent;
            if (strlen($source)>100000) throw new \RuntimeException('Map source script exceeds the supported size limit.');
            if (!preg_match_all('~\bvar\s+map_locations\s*=~',$source,$matches,PREG_OFFSET_CAPTURE)) continue;
            foreach ($matches[0] as [$assignment,$offset]) {
                $start=$offset+strlen($assignment);
                $start+=strspn($source," \t\r\n",$start);
                if (($source[$start]??'')!=='[') throw new \RuntimeException('map_locations must be a literal JSON array.');
                $end=self::jsonArrayEnd($source,$start);
                if ($end===null) throw new \RuntimeException('map_locations JSON array is incomplete.');
                $after=$end+1;
                $after+=strspn($source," \t\r\n",$after);
                if (($source[$after]??'')!==';') throw new \RuntimeException('map_locations must end as a standalone literal assignment.');
                $assignments[]=substr($source,$start,$end-$start+1);
            }
        }
        if (count($assignments)!==1) throw new \RuntimeException('Expected exactly one literal map_locations assignment.');
        $json=$assignments[0];
        if (self::jsonHasDuplicateObjectKeys($json)) throw new \RuntimeException('map_locations contains duplicate object keys.');
        try {
            $locations=json_decode($json,true,16,JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('map_locations is not valid JSON.',0,$e);
        }
        if (!is_array($locations) || !self::isListArray($locations) || count($locations)>100) {
            throw new \RuntimeException('map_locations must be a JSON list containing no more than 100 markers.');
        }
        $validated=[];
        foreach ($locations as $index=>$location) {
            if (!is_array($location) || self::isListArray($location) || count($location)!==3
                || array_diff(array_keys($location),['lat','lng','html'])
                || !array_key_exists('lat',$location) || !array_key_exists('lng',$location) || !array_key_exists('html',$location)) {
                throw new \RuntimeException('Map marker '.($index+1).' has an unsupported structure.');
            }
            if ((!is_int($location['lat']) && !is_float($location['lat'])) || !is_finite((float)$location['lat'])
                || (float)$location['lat'] < -85.05112878 || (float)$location['lat'] > 85.05112878
                || (!is_int($location['lng']) && !is_float($location['lng'])) || !is_finite((float)$location['lng'])
                || (float)$location['lng'] < -180 || (float)$location['lng'] > 180) {
                throw new \RuntimeException('Map marker '.($index+1).' has invalid coordinates.');
            }
            if (!is_string($location['html'])) throw new \RuntimeException('Map marker '.($index+1).' has invalid HTML data.');
            $marker=$this->parseMapMarkerHtml($location['html'],$host);
            $validated[]=['lat'=>(float)$location['lat'],'lng'=>(float)$location['lng']]+$marker;
        }
        return $validated;
    }
    private static function jsonArrayEnd(string $source,int $start): ?int
    {
        $length=strlen($source);
        if (($source[$start]??'')!=='[') return null;
        $depth=0; $inString=false; $escaped=false;
        for ($i=$start;$i<$length;++$i) {
            $char=$source[$i];
            if ($inString) {
                if ($escaped) $escaped=false;
                elseif ($char==='\\') $escaped=true;
                elseif ($char==='"') $inString=false;
                continue;
            }
            if ($char==='"') $inString=true;
            elseif ($char==='[') ++$depth;
            elseif ($char===']' && --$depth===0) return $i;
        }
        return null;
    }
    private static function isListArray(array $value): bool
    {
        return !$value || array_keys($value)===range(0,count($value)-1);
    }
    private static function jsonHasDuplicateObjectKeys(string $json): bool
    {
        $objects=[]; $length=strlen($json);
        for ($i=0;$i<$length;++$i) {
            if ($json[$i]==='"') {
                $start=$i++;
                for (;$i<$length;++$i) {
                    if ($json[$i]==='\\') { ++$i; continue; }
                    if ($json[$i]==='"') break;
                }
                $end=$i;
                while (++$i<$length && ctype_space($json[$i])) {}
                if (($json[$i]??'')===':' && $objects) {
                    $key=json_decode(substr($json,$start,$end-$start+1),true);
                    $objectIndex=array_key_last($objects);
                    if (!is_string($key) || array_key_exists($key,$objects[$objectIndex])) return true;
                    $objects[$objectIndex][$key]=true;
                }
                --$i;
            } elseif ($json[$i]==='{') {
                $objects[]=[];
            } elseif ($json[$i]==='}' && $objects) {
                array_pop($objects);
            }
        }
        return false;
    }
    private function parseMapMarkerHtml(string $html,string $host): array
    {
        if ($html==='' || strlen($html)>16384) throw new \RuntimeException('Map marker HTML is empty or exceeds the supported size limit.');
        $doc=new \DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8"><div id="eei-map-marker">'.$html.'</div>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
        $xp=new \DOMXPath($doc);
        $wrapper=$xp->query('//*[@id="eei-map-marker"]')->item(0);
        $balloons=$xp->query('.//*[contains(concat(" ",normalize-space(@class)," ")," geolocation_balloon ")]',$wrapper);
        if (!$wrapper || $balloons->length!==1) throw new \RuntimeException('Map marker HTML must contain exactly one geolocation balloon.');
        $balloon=$balloons->item(0);
        foreach ($wrapper->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->getNodePath()!==$balloon->getNodePath()) {
                throw new \RuntimeException('Map marker HTML contains content outside its geolocation balloon.');
            }
            if ($child instanceof \DOMText && trim($child->nodeValue)!=='') {
                throw new \RuntimeException('Map marker HTML contains text outside its geolocation balloon.');
            }
        }
        foreach (array_merge([$balloon],iterator_to_array($xp->query('.//*',$balloon))) as $element) {
            $tag=strtolower($element->tagName);
            $allowed=['div'=>['class'],'a'=>['class','href'],'img'=>['src','alt'],'p'=>[]];
            if (!isset($allowed[$tag])) {
                throw new \RuntimeException('Map marker HTML contains unsupported markup.');
            }
            foreach ($element->attributes as $attribute) {
                if (!in_array(strtolower($attribute->name),$allowed[$tag],true)) {
                    throw new \RuntimeException('Map marker HTML contains an unsupported attribute.');
                }
            }
        }
        $titleContainers=$xp->query('.//*[contains(concat(" ",normalize-space(@class)," ")," geolocation_balloon_title ")]',$balloon);
        $anchors=$xp->query('.//a',$balloon);
        $itemAnchors=$xp->query('.//a[contains(concat(" ",normalize-space(@class)," ")," exhibit-item-link ")]',$balloon);
        $images=$xp->query('.//img',$balloon);
        $titleAnchors=$titleContainers->length===1?$xp->query('.//a',$titleContainers->item(0)):null;
        if ($titleContainers->length!==1 || $anchors->length!==2 || $itemAnchors->length!==2 || $images->length!==1
            || !$titleAnchors || $titleAnchors->length!==1 || $xp->query('.//img',$titleAnchors->item(0))->length) {
            throw new \RuntimeException('Map marker must contain one title link and one thumbnail link to the same item.');
        }
        $titleAnchor=$titleAnchors->item(0);
        $imageAnchor=null;
        foreach ($anchors as $anchor) if ($xp->query('.//img',$anchor)->length===1) $imageAnchor=$anchor;
        if (!$imageAnchor || $imageAnchor->getNodePath()===$titleAnchor->getNodePath()) {
            throw new \RuntimeException('Map marker thumbnail association is ambiguous.');
        }
        if ($titleContainers->item(0)->parentNode!==$balloon || $titleAnchor->parentNode!==$titleContainers->item(0)
            || $imageAnchor->parentNode!==$balloon || $images->item(0)->parentNode!==$imageAnchor) {
            throw new \RuntimeException('Map marker contains an unsupported structure.');
        }
        $ids=[];
        foreach ([$titleAnchor,$imageAnchor] as $anchor) {
            $href=$anchor->getAttribute('href');
            $parts=parse_url($href);
            if ($parts===false || isset($parts['query']) || isset($parts['fragment'])) throw new \RuntimeException('Map marker item links must not contain queries or fragments.');
            $id=$this->itemId($href,$host);
            if ($id===null) throw new \RuntimeException('Map marker item link is not a same-source Classic item reference.');
            $ids[$id]=true;
        }
        if (count($ids)!==1) throw new \RuntimeException('Map marker title and thumbnail links refer to different items.');
        $title=trim(preg_replace('/\s+/u',' ',(string)$titleAnchor->textContent));
        if ($title==='' || strlen($title)>500) throw new \RuntimeException('Map marker title is empty or exceeds the supported size limit.');
        $src=$images->item(0)->getAttribute('src');
        if ($src==='' || preg_match('~[\x00-\x20\x7f]~',$src) || self::mediaUrlIdentity($src,$host)===null) throw new \RuntimeException('Map marker thumbnail reference is malformed.');
        $captionContainers=$xp->query('.//*[contains(concat(" ",normalize-space(@class)," ")," exhibit-item-caption ")]',$balloon);
        $metadataContainers=$xp->query('.//*[contains(concat(" ",normalize-space(@class)," ")," slide-meta ")]',$balloon);
        if ($captionContainers->length!==$metadataContainers->length || $captionContainers->length>1) {
            throw new \RuntimeException('Map marker caption association is ambiguous.');
        }
        $caption='';
        if ($captionContainers->length) {
            $captionNode=$captionContainers->item(0);
            if ($captionNode->parentNode!==$metadataContainers->item(0) || $metadataContainers->item(0)->parentNode!==$balloon) throw new \RuntimeException('Map marker caption association is ambiguous.');
            foreach ($captionNode->childNodes as $child) {
                if ($child instanceof \DOMText && trim($child->nodeValue)==='') continue;
                if (!$child instanceof \DOMElement || strtolower($child->tagName)!=='p' || $child->getElementsByTagName('*')->length) {
                    throw new \RuntimeException('Map marker caption contains unsupported markup.');
                }
                $caption.='<p>'.htmlspecialchars($child->textContent,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p>';
            }
        }
        $paragraphs=$captionContainers->length?$xp->query('./p',$captionContainers->item(0))->length:0;
        if ($xp->query('.//*',$balloon)->length!==4+($captionContainers->length?2+$paragraphs:0)
            || $xp->query('.//comment() | .//processing-instruction()',$balloon)->length) {
            throw new \RuntimeException('Map marker HTML contains unsupported markup.');
        }
        foreach ($xp->query('.//text()',$balloon) as $text) {
            if (trim($text->nodeValue)==='') continue;
            $insideTitle=false; $insideCaption=false;
            for ($parent=$text->parentNode;$parent && $parent!==$balloon;$parent=$parent->parentNode) {
                if ($parent===$titleAnchor) $insideTitle=true;
                if ($captionContainers->length && $parent===$captionContainers->item(0)) $insideCaption=true;
            }
            if (!$insideTitle && !$insideCaption) throw new \RuntimeException('Map marker contains unsupported text.');
        }
        return ['item_id'=>(int)array_key_first($ids),'title'=>$title,'src'=>self::urlWithoutSignedQuery($src),'alt'=>$images->item(0)->getAttribute('alt'),'caption'=>$caption];
    }
    private function attachmentCaptions(\DOMXPath $xp,\DOMNode $block,array $anchors): array
    {
        $all=$this->captionContainers($xp,$block); $used=[]; $result=[];
        foreach ($anchors as $anchor) {
            $candidate=null;
            $next=$anchor->nextSibling;
            while ($next && !($next instanceof \DOMElement)) $next=$next->nextSibling;
            if ($next && !$xp->query('descendant-or-self::a[.//img][not(ancestor::object)] | descendant-or-self::iframe[not(ancestor::object) and not(ancestor::*[contains(concat(" ",normalize-space(@class)," ")," exhibit-item-caption ")])] | descendant-or-self::object[not(ancestor::object) and not(ancestor::*[contains(concat(" ",normalize-space(@class)," ")," exhibit-item-caption ")])]',$next)->length) {
                $siblings=$this->captionContainers($xp,$next);
                if (count($siblings)>1) { $result[]=null; continue; }
                if (count($siblings)===1) $candidate=$siblings[0];
            }
            if (!$candidate) {
                $parent=$anchor->parentNode;
                $near=$this->captionContainers($xp,$parent);
                if ($xp->query('.//a[@href][.//img][not(ancestor::object)] | .//iframe[not(ancestor::object) and not(ancestor::*[contains(concat(" ",normalize-space(@class)," ")," exhibit-item-caption ")])] | .//object[not(ancestor::object) and not(ancestor::*[contains(concat(" ",normalize-space(@class)," ")," exhibit-item-caption ")])]',$parent)->length===1) {
                    if (count($near)>1) { $result[]=null; continue; }
                    if (count($near)===1) $candidate=$near[0];
                }
            }
            if ($candidate) {
                $key=$candidate->getNodePath();
                if (isset($used[$key])) { $result[]=null; continue; }
                $used[$key]=true;
            }
            $result[]=$candidate ?: false;
        }
        foreach ($all as $caption) {
            if (!isset($used[$caption->getNodePath()])) {
                if (!$anchors) throw new \RuntimeException('Ambiguous caption without an image attachment.');
                return array_fill(0,count($anchors),null);
            }
        }
        return $result;
    }
    private function captionContainers(\DOMXPath $xp,\DOMNode $root): array
    {
        $query='descendant-or-self::*[contains(concat(" ",normalize-space(@class)," ")," exhibit-item-caption ")]';
        $containers=[];
        foreach ($xp->query($query,$root) as $caption) {
            $text=html_entity_decode((string)$caption->textContent,ENT_QUOTES|ENT_HTML5,'UTF-8');
            $text=preg_replace('/[\s\x{00a0}\x{00ad}\x{2007}\x{202f}\x{200b}\x{2060}\x{feff}]+/u','',$text);
            if ($text==='') continue;
            $nested=false;
            foreach ($xp->query('.//*[contains(concat(" ",normalize-space(@class)," ")," exhibit-item-caption ")]',$caption) as $nestedCaption) {
                if ($nestedCaption=== $caption) continue;
                $nestedText=html_entity_decode((string)$nestedCaption->textContent,ENT_QUOTES|ENT_HTML5,'UTF-8');
                $nestedText=preg_replace('/[\s\x{00a0}\x{00ad}\x{2007}\x{202f}\x{200b}\x{2060}\x{feff}]+/u','',$nestedText);
                if ($nestedText!=='') { $nested=true; break; }
            }
            if (!$nested) $containers[]=$caption;
        }
        return $containers;
    }
    private function hasExhibitItemAncestor(\DOMNode $node): bool
    {
        for ($ancestor=$node;$ancestor instanceof \DOMElement;$ancestor=$ancestor->parentNode) {
            if (preg_match('~(?:^|\s)(?:exhibit-item|exhibit-gallery-item)(?:\s|$)~',$ancestor->getAttribute('class'))) return true;
        }
        return false;
    }
    private function hasSourceHostImageLink($anchor,$host): bool
    {
        if (!$anchor instanceof \DOMElement || strtolower($anchor->tagName)!=='a') return false;
        $parts=parse_url($anchor->getAttribute('href'));
        if ($parts===false || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) return false;
        if (isset($parts['scheme']) && strtolower($parts['scheme'])!=='https') return false;
        if (isset($parts['host'])) return strtolower($parts['host'])===strtolower($host);
        return !isset($parts['scheme']) && isset($parts['path']) && $parts['path']!=='';
    }
    private function replaceNarrativeImages(\DOMNode $root,string $host,bool $allowArchival): array
    {
        $xp=new \DOMXPath($root->ownerDocument);
        $images=iterator_to_array($xp->query('.//img',$root));
        $external=[]; $ambiguous=[];
        foreach ($images as $img) {
            $anchor=$img->parentNode;
            while ($anchor && !($anchor instanceof \DOMElement && strtolower($anchor->tagName)==='a')) $anchor=$anchor->parentNode;
            $itemId=$anchor instanceof \DOMElement?$this->itemId($anchor->getAttribute('href'),$host):null;
            if ($itemId!==null) {
                if ($allowArchival) continue;
                $ambiguous[]=['description'=>'An archival image is outside a supported attachment block.'];
                continue;
            }
            if ($this->hasExhibitItemAncestor($img) || $this->hasSourceHostImageLink($anchor,$host)) {
                $ambiguous[]=['description'=>'An image has a same-source archival link but no verified item association.'];
                continue;
            }
            $description=trim($img->getAttribute('alt'));
            if ($description==='') $description=trim($img->getAttribute('title'));
            $fallback=$description!==''
                ? 'External image not imported: '.$description.'.'
                : 'External image not imported; consult the original page for its visual content.';
            $external[]=['description'=>$description!==''?$description:'No descriptive alternative text was provided.'];
            $span=$root->ownerDocument->createElement('span');
            $span->appendChild($root->ownerDocument->createTextNode($fallback));
            if ($img->parentNode) $img->parentNode->replaceChild($span,$img);
        }
        return ['external'=>$external,'ambiguous'=>$ambiguous];
    }
    private function landingNarrativeHtml(\DOMNode $sourceRoot,string $title,string $host,array $context,array &$warnings,array &$externalImages): string
    {
        $root=$sourceRoot->cloneNode(true);
        $xp=new \DOMXPath($root->ownerDocument);
        $chrome=$xp->query('.//nav | .//header | .//footer | .//*[@role="navigation"] | .//*[@id="exhibit-pages" or @id="exhibit-page-navigation" or @id="exhibit-page-nav" or @id="exhibit-nav-prev" or @id="exhibit-nav-next"] | .//*[contains(concat(" ",normalize-space(@class)," ")," exhibit-page-nav ") or contains(concat(" ",normalize-space(@class)," ")," exhibit-page-navigation ") or contains(concat(" ",normalize-space(@class)," ")," pagination ")]',$root);
        foreach (iterator_to_array($chrome) as $node) if ($node->parentNode) $node->parentNode->removeChild($node);
        foreach (iterator_to_array($xp->query('.//h1 | .//h2',$root)) as $heading) {
            if (trim(preg_replace('/\s+/u',' ',$heading->textContent))===trim(preg_replace('/\s+/u',' ',$title)) && $heading->parentNode) {
                $heading->parentNode->removeChild($heading);
            }
        }
        $imageResults=$this->replaceNarrativeImages($root,$host,false);
        if ($imageResults['ambiguous']) throw new \RuntimeException($imageResults['ambiguous'][0]['description']);
        $externalImages=$imageResults['external'];
        $html='';
        foreach ($root->childNodes as $child) $html.=$this->safeText($child,$context,$warnings);
        return $html;
    }
    private function mediaItemIdForNode(\DOMXPath $xp,\DOMNode $node,\DOMNode $block,$host)
    {
        for ($ancestor=$node->parentNode;$ancestor;$ancestor=$ancestor->parentNode) {
            $links=$xp->query('.//a[@href]',$ancestor);
            $ids=[];
            if ($ancestor instanceof \DOMElement && strtolower($ancestor->tagName)==='a' && $id=$this->itemId($ancestor->getAttribute('href'),$host)) $ids[$id]=true;
            foreach ($links as $link) if ($id=$this->itemId($link->getAttribute('href'),$host)) $ids[$id]=true;
            if (count($ids)>1) return null;
            if ($ids) return (int)array_key_first($ids);
            if ($ancestor===$block) break;
        }
        return null;
    }
    private function textContext(\DOMNode $root,string $base): array
    {
        $xp=new \DOMXPath($root->ownerDocument); $references=[]; $destinations=[];
        foreach ($xp->query('.//a[starts-with(@href,"#")]',$root) as $link) {
            $fragment=substr($link->getAttribute('href'),1);
            if ($fragment==='') continue;
            if (preg_match('~%(?![0-9a-fA-F]{2})~',$fragment)) throw new \RuntimeException('A fragment reference has an unsafe identifier.');
            $id=rawurldecode($fragment);
            if (!preg_match('~^[A-Za-z0-9_:.-]{1,128}$~D',$id)) throw new \RuntimeException('A fragment reference has an unsafe identifier.');
            $references[$id]=true;
        }
        foreach ($xp->query('.//*[@id or (self::a and @name)]',$root) as $node) {
            $ids=array_unique([$node->getAttribute('id'),$node->nodeName==='a'?$node->getAttribute('name'):'']);
            $referenced=0;
            foreach ($ids as $id) {
                if ($id!=='' && isset($references[$id])) {
                    $destinations[$id]=($destinations[$id]??0)+1;
                    ++$referenced;
                }
            }
            if ($referenced>1) throw new \RuntimeException('Multiple fragment identifiers share one source destination; review the source.');
        }
        $ids=[]; $generated=[]; $prefix='eei-'.substr(hash('sha256',$base),0,24).'-';
        foreach ($references as $id=>$_) {
            if (($destinations[$id]??0)>1) throw new \RuntimeException('Ambiguous duplicate fragment destination in source content.');
            if (($destinations[$id]??0)!==1) throw new \RuntimeException('A footnote destination is missing from the source content.');
            $normalized=$prefix.substr(hash('sha256',$id),0,32);
            if (isset($generated[$normalized])) throw new \RuntimeException('Normalized fragment identifier collision.');
            $generated[$normalized]=true;
            $ids[$id]=$normalized;
        }
        return ['base'=>$base,'ids'=>$ids];
    }
    private function safeText($n,array $context=[],array &$warnings=[])
    {
        if ($n instanceof \DOMText) return htmlspecialchars($n->nodeValue,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        if (!$n instanceof \DOMElement) return '';
        $tag=strtolower($n->tagName);
        if (in_array($tag,['script','style','iframe','object','embed','img','svg','form','nav'],true)) {
            if ($tag!=='img' && $tag!=='nav') $warnings[]='Unsafe or unsupported '.$tag.' content was removed.';
            return '';
        }
        $inner=''; foreach ($n->childNodes as $child) $inner.=$this->safeText($child,$context,$warnings);
        $id=$n->getAttribute('id');
        if (!isset($context['ids'][$id]) && $tag==='a') $id=$n->getAttribute('name');
        $idAttr=isset($context['ids'][$id]) ? ' id="'.htmlspecialchars($context['ids'][$id],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'"' : '';
        foreach ($n->attributes as $attr) {
            $name=strtolower($attr->name);
            if (in_array($name,['id','name'],true) || ($tag==='a' && $name==='href')) continue;
            if ($name==='class' && in_array($tag,['div','section','figure','figcaption'],true) && preg_match('~\b(exhibit-block|exhibit-items|gallery|slide-meta|exhibit-item-caption)\b~',$attr->value)) continue;
            $warnings[]='Formatting or attributes were removed from '.$tag.' content.';
        }
        if ($tag==='a') {
            $href=$this->safeHref($n->getAttribute('href'),$context);
            if ($n->hasAttribute('href') && $href===null) $warnings[]='An unsafe or unresolved hyperlink was removed.';
            if ($href!==null || $idAttr!=='') return '<a'.$idAttr.($href!==null?' href="'.htmlspecialchars($href,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'"':'').'>'.$inner.'</a>';
            return $inner;
        }
        if ($tag==='br') return '<br>';
        if (in_array($tag,['p','strong','b','em','i','u','ul','ol','li','blockquote','h2','h3','h4','h5','h6','sup','sub'],true)) return '<'.$tag.$idAttr.'>'.$inner.'</'.$tag.'>';
        if (in_array($tag,['div','span','section','figure','figcaption'],true)) return $idAttr!=='' ? '<'.($tag==='span'?'span':'div').$idAttr.'>'.$inner.'</'.($tag==='span'?'span':'div').'>' : $inner;
        $warnings[]='Unsupported '.$tag.' formatting was removed.';
        return $idAttr!=='' ? '<span'.$idAttr.'>'.$inner.'</span>' : $inner;
    }
    private function safeHref(string $href,array $context): ?string
    {
        if ($href==='' || preg_match('~[\x00-\x20\x7f\\\\]~',$href)) return null;
        if ($href[0]==='#') {
            $id=rawurldecode(substr($href,1));
            return isset($context['ids'][$id]) ? '#'.$context['ids'][$id] : null;
        }
        $parts=parse_url($href);
        if ($parts===false || isset($parts['user']) || isset($parts['pass'])) return null;
        if (isset($parts['scheme'])) {
            return in_array(strtolower($parts['scheme']),['http','https'],true) && filter_var($href,FILTER_VALIDATE_URL) ? $href : null;
        }
        if (isset($parts['host']) || !isset($context['base'])) return null;
        $base=parse_url($context['base']);
        $path=$parts['path']??'';
        if ($path==='') $path=$base['path']??'/';
        elseif ($path[0]!=='/') $path=substr($base['path'],0,strrpos($base['path'],'/')+1).$path;
        $segments=[];
        foreach (explode('/',$path) as $segment) {
            if ($segment==='..') array_pop($segments);
            elseif ($segment!=='' && $segment!=='.') $segments[]=$segment;
        }
        $url=$base['scheme'].'://'.$base['host'].'/'.implode('/',$segments);
        if (isset($parts['query'])) $url.='?'.$parts['query'];
        if (isset($parts['fragment'])) $url.='#'.$parts['fragment'];
        return filter_var($url,FILTER_VALIDATE_URL) ? $url : null;
    }
    private function checkPreservedHtml(array &$blocks,array &$warnings,array $context): void
    {
        $html=[];
        foreach ($blocks as &$block) {
            if ($block['o:layout']==='html') $html[]=&$block['o:data']['html'];
            if (isset($block['o:attachment'])) foreach ($block['o:attachment'] as &$attachment) $html[]=&$attachment['o:caption'];
            unset($attachment);
        }
        unset($block);
        $references=[]; $destinations=[]; $destinationHasContent=[]; $fallback=false;
        foreach ($html as $index=>$part) {
            $doc=new \DOMDocument();
            $doc->loadHTML('<?xml encoding="UTF-8"><div>'.$part.'</div>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
            $xp=new \DOMXPath($doc);
            foreach ($xp->query('//a[starts-with(@href,"#eei-")]') as $a) $references[substr($a->getAttribute('href'),1)]=true;
            foreach ($xp->query('//*[@id]') as $node) {
                $id=$node->getAttribute('id');
                if (isset($destinations[$id])) throw new \RuntimeException('Duplicate normalized fragment destination in preserved content.');
                $destinations[$id]=$index;
                $content=trim($node->textContent);
                if ($content==='') {
                    for ($sibling=$node->nextSibling; $sibling; $sibling=$sibling->nextSibling) {
                        if (trim($sibling->textContent)!=='') { $content=trim($sibling->textContent); break; }
                    }
                }
                $destinationHasContent[$id]=$content!=='';
            }
            if ($this->purifier) {
                $purified=$this->purifier->purify($part);
                $after=new \DOMDocument();
                $after->loadHTML('<?xml encoding="UTF-8"><div>'.$purified.'</div>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
                $afterXp=new \DOMXPath($after);
                if ($xp->query('//*[@id] | //a[starts-with(@href,"#eei-")]')->length) {
                    $beforeText=trim(preg_replace('~\s+~u',' ',$doc->getElementsByTagName('div')->item(0)->textContent));
                    $afterText=trim(preg_replace('~\s+~u',' ',$after->getElementsByTagName('div')->item(0)->textContent));
                    if ($beforeText!==$afterText) throw new \RuntimeException('Omeka HTML purification removes reference content; import blocked.');
                }
                foreach ($xp->query('//*[@id]') as $node) {
                    $id=$node->getAttribute('id'); $found=false;
                    foreach ($afterXp->query('//*[@id]') as $retained) if ($retained->getAttribute('id')===$id) $found=true;
                    if (!$found) $fallback=true;
                }
                foreach ($xp->query('//a[starts-with(@href,"#eei-")]') as $node) {
                    $href=$node->getAttribute('href'); $found=false;
                    foreach ($afterXp->query('//a[@href]') as $retained) if ($retained->getAttribute('href')===$href) $found=true;
                    if (!$found) $fallback=true;
                }
                if ($doc->saveHTML($doc->getElementsByTagName('div')->item(0))!==$after->saveHTML($after->getElementsByTagName('div')->item(0))) $warnings[]='Omeka HTML purification may alter formatting; review the destination page.';
            }
        }
        foreach ($references as $id=>$_) if (!isset($destinations[$id])) throw new \RuntimeException('A footnote destination is outside the preserved content; review the source.');
        if (!$fallback) return;
        $originalIds=array_flip($context['ids']??[]);
        foreach ($references as $id=>$_) {
            if (!isset($originalIds[$id])) throw new \RuntimeException('A normalized fragment identifier has no source destination.');
            if (!$destinationHasContent[$id]) throw new \RuntimeException('Footnote reference content cannot be preserved safely when its destination is empty.');
        }
        foreach ($html as &$part) {
            $doc=new \DOMDocument();
            $doc->loadHTML('<?xml encoding="UTF-8"><div>'.$part.'</div>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
            $xp=new \DOMXPath($doc);
            foreach ($xp->query('//a[starts-with(@href,"#eei-")]') as $a) {
                $id=substr($a->getAttribute('href'),1);
                if (!isset($originalIds[$id])) throw new \RuntimeException('A normalized fragment identifier has no source destination.');
                $a->setAttribute('href',$context['base'].'#'.rawurlencode($originalIds[$id]));
                $a->appendChild($doc->createTextNode(' (reference on original page)'));
            }
            foreach ($xp->query('//*[@id]') as $node) $node->removeAttribute('id');
            $root=$doc->getElementsByTagName('div')->item(0);
            $part='';
            foreach ($root->childNodes as $child) $part.=$doc->saveHTML($child);
            $before=trim(preg_replace('~\s+~u',' ',html_entity_decode(strip_tags($part),ENT_QUOTES|ENT_HTML5,'UTF-8')));
            $purified=$this->purifier->purify($part);
            $purified=$this->purifier->purify($purified);
            $after=trim(preg_replace('~\s+~u',' ',html_entity_decode(strip_tags($purified),ENT_QUOTES|ENT_HTML5,'UTF-8')));
            if ($before!==$after) throw new \RuntimeException('Omeka HTML purification removes reference content; import blocked.');
            $afterDoc=new \DOMDocument();
            $afterDoc->loadHTML('<?xml encoding="UTF-8"><div>'.$purified.'</div>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
            $afterXp=new \DOMXPath($afterDoc);
            foreach ($xp->query('//a[contains(@href,"#")]') as $link) {
                $href=$link->getAttribute('href'); $found=false;
                foreach ($afterXp->query('//a[@href]') as $retained) if ($retained->getAttribute('href')===$href) $found=true;
                if (!$found) throw new \RuntimeException('Omeka HTML purification removes reference fallback links; import blocked.');
            }
        }
        unset($part);
        $warnings[]='Omeka HTML purification removes internal footnote anchors. Reference text is retained; links point to the original page instead. Review references and accessibility.';
    }
    private function itemId($href,$host)
    {
        $parts=parse_url($href);
        if ($parts===false || isset($parts['user']) || isset($parts['port'])) return null;
        if (isset($parts['host']) && (strtolower($parts['host'])!==$host || (isset($parts['scheme']) && strtolower($parts['scheme'])!=='https'))) return null;
        if (isset($parts['scheme']) && !isset($parts['host'])) return null;
        if (preg_match('~^/(?:items/show|exhibits/show/[^/]+/item)/([1-9][0-9]{0,9})/?$~D',$parts['path'] ?? '',$m)) return (int)$m[1];
        return null;
    }
    private function path($href,$host,$basePath='/exhibits/browse')
    {
        return self::normalizeExhibitPath($href,$host,$basePath);
    }
    public static function fetchSource($host,$path,$resolve=null,$request=null,$requestBudget=null)
    {
        if (!preg_match('~^[a-z0-9][a-z0-9-]*\.omeka\.net$~D',$host)) throw new \RuntimeException('Invalid source hostname.');
        $initialPath=parse_url($path,PHP_URL_PATH);
        $apiItem=null;
        if ($initialPath==='/api/files') {
            $apiItem=self::filesQueryItem(parse_url($path,PHP_URL_QUERY)??'');
            if ($apiItem===null) throw new \RuntimeException('Invalid Classic Files API request.');
            $scope='api';
        } elseif (preg_match('~^/exhibits/show/([^/]+)(?:/|$)~D',(string)$initialPath,$m)) {
            $scope='/exhibits/show/'.$m[1];
        } elseif (preg_match('~^/exhibits(?:/browse)?/?$~D',(string)$initialPath)) {
            $scope=null;
        } else throw new \RuntimeException('Invalid source request path.');
        $current=self::redirectPath($host,$path,'/',$scope,$apiItem);
        $seen=[]; $hops=0;
        while (true) {
            if (isset($seen[$current])) throw new \RuntimeException('Redirect rejected: redirect loop detected.');
            $seen[$current]=true;
            $ip=$resolve ? $resolve($host) : gethostbyname($host);
            if (!self::publicAddress($ip)) throw new \RuntimeException('Source request rejected: hostname did not resolve to a public IPv4 address.');
            if (!$request) {
                $now=hrtime(true);
                if (self::$lastSourceRequestAt!==null) {
                    $remaining=200000000-($now-self::$lastSourceRequestAt);
                    if ($remaining>0) usleep((int)ceil($remaining/1000));
                }
                self::$lastSourceRequestAt=hrtime(true);
            }
            $timeoutMs=$requestBudget ? $requestBudget() : null;
            $response=$request ? $request($host,$current,$ip) : self::sourceRequest($host,$current,$ip,$timeoutMs);
            $status=$response['status'];
            if ($status===200) return ['body'=>$response['body'],'path'=>$current];
            if ($status===429) throw self::rateLimitException($current,$response['retry_after']??null);
            if (!in_array($status,[301,302,303,307,308],true)) throw new \RuntimeException('Source request failed (HTTP '.$status.').');
            if ($hops>=5) throw new \RuntimeException('Redirect rejected: maximum of five hops exceeded.');
            if (!isset($response['location']) || !is_string($response['location']) || $response['location']==='') throw new \RuntimeException('Redirect rejected: missing or ambiguous Location header.');
            $current=self::redirectPath($host,$response['location'],$current,$scope,$apiItem);
            ++$hops;
        }
    }
    private static function rateLimitException($path,$retryAfter): SourceRateLimitException
    {
        $now=time(); $retryAt=null; $guidance='Wait before trying again, or contact the source administrator for guidance.';
        if (is_string($retryAfter) && preg_match('/^[0-9]+$/D',$retryAfter)) {
            $seconds=ltrim($retryAfter,'0');
            $seconds=$seconds===''?'0':$seconds;
            $limit=(string)(PHP_INT_MAX-$now);
            $retryAt=strlen($seconds)>strlen($limit) || (strlen($seconds)===strlen($limit) && strcmp($seconds,$limit)>0)
                ? PHP_INT_MAX : $now+(int)$seconds;
            $guidance=strlen($seconds)>12 ? 'The source requested a very long delay; contact the source administrator before retrying.' : 'Wait at least '.$seconds.' seconds from the response before retrying.';
            if ($retryAt<=253402300799) $guidance.=' Do not retry before '.gmdate('D, d M Y H:i:s',$retryAt).' GMT.';
        } elseif (is_string($retryAfter) && preg_match('/^(?:[A-Z][a-z]{2}, [0-9]{2} [A-Z][a-z]{2} [0-9]{4} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT|[A-Z][a-z]+, [0-9]{2}-[A-Z][a-z]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2} GMT|[A-Z][a-z]{2} [A-Z][a-z]{2} (?: [0-9]|[0-9]{2}) [0-9]{2}:[0-9]{2}:[0-9]{2} [0-9]{4})$/D',$retryAfter)) {
            $parsed=date_parse($retryAfter);
            $timestamp=$parsed['warning_count'] || $parsed['error_count'] ? false : strtotime($retryAfter.' UTC');
            if ($timestamp!==false) {
                $retryAt=$timestamp;
                $guidance='Do not retry before '.gmdate('D, d M Y H:i:s',$timestamp).' GMT; if limiting continues, contact the source administrator.';
            }
        }
        return new SourceRateLimitException('Source rate limit (HTTP 429) at '.(parse_url($path,PHP_URL_PATH) ?: '/').'. Further source requests stopped; no pages were created. '.$guidance.' Run a new preflight after waiting.',$retryAt);
    }
    private static function publicAddress($ip)
    {
        if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)) return false;
        $octets=array_values(unpack('C4',inet_pton($ip)));
        [$a,$b,$c]=$octets;
        return !($a===0 || $a===10 || $a===127 || $a>=224
            || ($a===100 && $b>=64 && $b<=127) || ($a===169 && $b===254)
            || ($a===172 && $b>=16 && $b<=31)
            || ($a===192 && (($b===0 && ($c===0 || $c===2)) || ($b===88 && $c===99) || $b===168))
            || ($a===198 && ($b===18 || $b===19 || ($b===51 && $c===100)))
            || ($a===203 && $b===0 && $c===113));
    }
    private static function redirectPath($host,$location,$base,$scope,$apiItem=null)
    {
        if (!is_string($location) || $location==='' || strlen($location)>4096 || preg_match('~[\x00-\x20\x7f\\\\]~',$location) || preg_match('~%(?![0-9a-fA-F]{2})~',$location)) throw new \RuntimeException('Redirect rejected: malformed destination URL.');
        $parts=parse_url($location);
        if ($parts===false || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) throw new \RuntimeException('Redirect rejected: malformed destination URL or credentials.');
        if (isset($parts['scheme']) && strtolower($parts['scheme'])!=='https') throw new \RuntimeException('Redirect rejected: only HTTPS is permitted.');
        if (isset($parts['host']) && strtolower($parts['host'])!==$host) throw new \RuntimeException('Redirect rejected: destination hostname differs from the source.');
        if (isset($parts['port']) && $parts['port']!==443) throw new \RuntimeException('Redirect rejected: destination port is not permitted.');
        if (isset($parts['scheme']) && !isset($parts['host'])) throw new \RuntimeException('Redirect rejected: malformed destination URL.');
        $path=$parts['path']??'';
        $baseParts=parse_url($base);
        if ($path==='') {
            $path=isset($parts['host']) ? '/' : ($baseParts['path']??'/');
        } elseif ($path[0]!=='/') {
            $basePath=$baseParts['path']??'/';
            $path=substr($basePath,0,strrpos($basePath,'/')+1).$path;
        }
        $trailing=substr($path,-1)==='/'; $segments=[];
        foreach (explode('/',$path) as $segment) {
            if ($segment==='' || $segment==='.') continue;
            if ($segment==='..') { array_pop($segments); continue; }
            $decoded=rawurldecode($segment);
            if (!preg_match('~^[A-Za-z0-9_.-]+$~D',$decoded) || $decoded==='.' || $decoded==='..') throw new \RuntimeException('Redirect rejected: malformed or unsafe destination path.');
            $segments[]=$segment;
        }
        $path='/'.implode('/',$segments).($trailing && $segments ? '/' : '');
        if ($apiItem!==null) {
            if ($path!=='/api/files' || self::filesQueryItem($parts['query']??'')!==$apiItem) throw new \RuntimeException('Redirect rejected: destination is outside the expected Classic Files API endpoint.');
        } elseif ($scope===null) {
            if (!preg_match('~^/exhibits(?:/browse)?/?$~D',$path)) throw new \RuntimeException('Redirect rejected: destination is outside the exhibition directory.');
        } elseif ($path!==$scope && $path!==$scope.'/' && !str_starts_with($path,$scope.'/')) {
            throw new \RuntimeException('Redirect rejected: destination is outside the selected exhibition.');
        } elseif (isset($parts['query'])) {
            throw new \RuntimeException('Redirect rejected: exhibition destination must not have a query string.');
        } elseif (preg_match('~^'.preg_quote($scope,'~').'/item/[1-9][0-9]*/?$~D',$path)) {
            throw new \RuntimeException('Redirect rejected: item URLs are not exhibition pages.');
        }
        $query=$parts['query']??'';
        if ($apiItem===null && $query!=='' && !preg_match('~^page=[1-9][0-9]*$~D',$query)) throw new \RuntimeException('Redirect rejected: only directory pagination queries are permitted.');
        return $path.($query!==''?'?'.$query:'');
    }
    private static function filesQueryItem($query)
    {
        if (!is_string($query) || $query==='') return null;
        $params=[];
        foreach (explode('&',$query) as $pair) {
            if (!preg_match('~^(item|page|per_page)=([1-9][0-9]*)$~D',$pair,$match) || isset($params[$match[1]])) return null;
            $value=(int)$match[2];
            if (($match[1]==='page' && $value>20) || ($match[1]==='per_page' && $value>50)) return null;
            $params[$match[1]]=$value;
        }
        return isset($params['item']) && $params['item']<=2147483647 ? $params['item'] : null;
    }
    private static function sourceRequest($host,$path,$ip,$timeoutMs=null)
    {
        $ch=curl_init('https://'.$host.$path); $body=''; $location=null; $retryAfter=null; $responseStatus=0; $headerBytes=0; $headersTooLarge=false;
        curl_setopt_array($ch,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>15,CURLOPT_RESOLVE=>[$host.':443:'.$ip],CURLOPT_PROXY=>'',CURLOPT_USERAGENT=>'ExpressExhibitImporter/0.0.9.8',
            CURLOPT_HEADERFUNCTION=>function($ch,$header) use (&$location,&$retryAfter,&$responseStatus,&$headerBytes,&$headersTooLarge) {
                $headerBytes+=strlen($header);
                if ($headerBytes>65536) { $headersTooLarge=true; return 0; }
                if (preg_match('~^HTTP/\\S+\\s+(\\d{3})~i',$header,$match)) { $location=null; $retryAfter=null; $responseStatus=(int)$match[1]; }
                elseif (stripos($header,'Location:')===0) $location=$location===null ? trim(substr($header,9)) : false;
                elseif (stripos($header,'Retry-After:')===0) $retryAfter=$retryAfter===null ? trim(substr($header,12)) : false;
                return strlen($header);
            },
            CURLOPT_WRITEFUNCTION=>function($ch,$chunk) use (&$body,&$responseStatus) { if ($responseStatus===429 || strlen($body)+strlen($chunk)>2000000) return 0; $body.=$chunk; return strlen($chunk); }]);
        if ($timeoutMs!==null) curl_setopt($ch,CURLOPT_TIMEOUT_MS,min(15000,$timeoutMs));
        $ok=curl_exec($ch); $status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $err=curl_error($ch); curl_close($ch);
        if ($status===429 && !$ok) return ['status'=>$status,'body'=>'','location'=>null,'retry_after'=>$headersTooLarge ? null : $retryAfter];
        if (!$ok) throw new \RuntimeException('Source request failed (HTTP '.$status.'): '.($headersTooLarge?'response headers exceed size limit':$err));
        return ['status'=>$status,'body'=>$body,'location'=>$location,'retry_after'=>$retryAfter];
    }
    protected function sourceFetch($host,$path) { return self::fetchSource($host,$path,null,null,$this->pdfFallbackActive ? fn()=>$this->pdfFallbackRequestBudget() : null); }
    protected function document($host,$path,&$resolvedPath=null)
    {
        $key=$host.':'.$path;
        if (!array_key_exists($key,$this->documentCache)) $this->documentCache=[$key=>$this->sourceFetch($host,$path)];
        $response=$this->documentCache[$key];
        $resolvedPath=$response['path'];
        $doc=new \DOMDocument(); $doc->loadHTML($response['body'],LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING); return $doc;
    }
}
