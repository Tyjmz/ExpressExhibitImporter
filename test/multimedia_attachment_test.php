<?php
namespace Laminas\Mvc\Controller { class AbstractActionController {} }
namespace Laminas\View\Model { class ViewModel {
    public $data;
    public function __construct($data) { $this->data=$data; }
    public function setTemplate($template) {}
} }
namespace Laminas\Session { class Container {
    public static $values=[];
    public function __construct($name) {}
    public function __get($key) { return self::$values[$key]??null; }
    public function __set($key,$value) { self::$values[$key]=$value; }
    public function __unset($key) { unset(self::$values[$key]); }
} }
namespace Omeka\File\Store { class Local {
    private $path;
    public function __construct($path) { $this->path=$path; }
    public function getLocalPath($path) { return $this->path.'/'.$path; }
} }
namespace Omeka\Module { class Manager { const STATE_ACTIVE='active'; } }
namespace {
require_once __DIR__.'/../src/Controller/IndexController.php';

use ExpressExhibitImporter\Controller\IndexController;
use ExpressExhibitImporter\Controller\MediaResolutionException;

function multimediaCheck($condition,$message) {
    if (!$condition) throw new RuntimeException('FAIL: '.$message);
}
function multimediaFailure($callback,$status,$message) {
    try { $callback(); }
    catch (MediaResolutionException $e) {
        multimediaCheck($e->status===$status,$message.' (got '.$e->status.')');
        return;
    }
    throw new RuntimeException('FAIL: '.$message.' did not fail');
}
class MultimediaDatabase {
    public $localPdfCandidates=[];
    public $pdfMappings=[];
    public $pdfMappingsById=null;
    public $itemMappings=null;
    public $itemMappingsById=null;
    public $queries=[];
    public $conflict=false;
    public function fetchAllAssociative($sql,$params) {
        $this->queries[]=[$sql,$params];
        if (str_contains($sql,'FROM media m')) return $this->localPdfCandidates;
        if (str_contains($sql,'r.item_id = ?')) return $this->pdfMappingsById!==null ? ($this->pdfMappingsById[$params[0]]??[]) : $this->pdfMappings;
        if (str_contains($sql,'remote_type = ?')) {
            if ($this->itemMappingsById!==null) return $this->itemMappingsById[end($params)]??[];
            return $this->itemMappings ?? [['item_id'=>700]];
        }
        return [['item_id'=>700]];
    }
    public function fetchOne($sql,$params) { return $this->conflict ? 42 : false; }
}
class MultimediaMedia {
    private $id;
    private $source;
    private $owner;
    private $mime;
    public function __construct($id,$source,$owner,$mime) { $this->id=$id; $this->source=$source; $this->owner=$owner; $this->mime=$mime; }
    public function id() { return $this->id; }
    public function source() { return $this->source; }
    public function item() { return $this->owner; }
    public function mediaType() { return $this->mime; }
    public function hasThumbnails() { return true; }
}
class MissingThumbMedia extends MultimediaMedia {
    public function hasThumbnails() { return false; }
}
class MultimediaItem {
    private $id;
    private $media=[];
    public function __construct($id) { $this->id=$id; }
    public function id() { return $this->id; }
    public function media() { return $this->media; }
    public function setMedia($media) { $this->media=$media; }
}
class MultimediaResponse {
    private $item;
    public function __construct($item) { $this->item=$item; }
    public function getContent() { return $this->item; }
}
class MultimediaApi {
    public $item;
    public function __construct($item) { $this->item=$item; }
    public function read($type,$id) {
        if ($type!=='items' || (int)$id!==700) throw new RuntimeException('Unexpected local item lookup.');
        return new MultimediaResponse($this->item);
    }
}
class MismatchedMapApi {
    public function read($type,$id) {
        return new MultimediaResponse(new MultimediaItem(701));
    }
}
class MapFixtureApi {
    public $items=[];
    public function read($type,$id) {
        if ($type!=='items' || !isset($this->items[$id])) throw new RuntimeException('Unexpected local map item lookup.');
        return new MultimediaResponse($this->items[$id]);
    }
}
class MapFixtureManager {
    public $state='active';
    public $version='2.4.1';
    public $codeVersion='2.4.1';
    public $installed=true;
    public function getModule($name) { return $name==='Mapping' && $this->installed ? $this : false; }
    public function getState() { return $this->state; }
    public function getDb($key) { return $key==='version' ? $this->version : null; }
    public function getIni($key) { return $key==='version' ? $this->codeVersion : null; }
}
class MultimediaController extends IndexController {
    public $html;
    public $records=[];
    public $recordsByPage=null;
    public $recordsByItem=null;
    public $queries=[];
    public $rateLimited=false;
    public $apiFailure=false;
    protected function document($host,$path,&$resolvedPath=null) {
        $resolvedPath=$path;
        $doc=new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8">'.$this->html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
        return $doc;
    }
    protected function fileApiPage($host,$path) {
        $this->queries[]=$path;
        if ($this->rateLimited) throw new \ExpressExhibitImporter\Controller\SourceRateLimitException('HTTP 429');
        if ($this->apiFailure) throw new RuntimeException('Synthetic API failure.');
        if ($this->recordsByPage!==null) {
            parse_str((string)parse_url($path,PHP_URL_QUERY),$query);
            return $this->recordsByPage[(int)$query['page']]??[];
        }
        if ($this->recordsByItem!==null) {
            parse_str((string)parse_url($path,PHP_URL_QUERY),$query);
            return $this->recordsByItem[(int)$query['item']]??[];
        }
        return $this->records;
    }
}
class MultimediaBatchController extends MultimediaController {
    public $pages=[];
    protected function document($host,$path,&$resolvedPath=null) {
        $resolvedPath=$path;
        if (!isset($this->pages[$path])) throw new RuntimeException('Unexpected synthetic page.');
        $doc=new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8">'.$this->pages[$path],LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
        return $doc;
    }
}
class BatchActionParams {
    public $query=[];
    public $post=[];
    public function fromQuery($key,$default=null) { return $this->query[$key]??$default; }
    public function fromPost($key,$default=null) { return $this->post[$key]??$default; }
}
class BatchActionController extends MultimediaBatchController {
    public $input;
    public $isPost=false;
    public function params() { return $this->input; }
    public function getRequest() { return new class($this->isPost) {
        private $post;
        public function __construct($post) { $this->post=$post; }
        public function isPost() { return $this->post; }
    }; }
}
class TransportBatchActionController extends IndexController {
    public $input;
    public $isPost=false;
    public $pages=[];
    public $requests=[];
    public $rateLimitedPath=null;
    public function params() { return $this->input; }
    public function getRequest() { return new class($this->isPost) {
        private $post;
        public function __construct($post) { $this->post=$post; }
        public function isPost() { return $this->post; }
    }; }
    protected function sourceFetch($host,$path) {
        return self::fetchSource($host,$path,fn($host)=>'93.184.216.34',function($host,$path,$ip) {
            $this->requests[]=$path;
            if ($path===$this->rateLimitedPath) return ['status'=>429,'body'=>'','retry_after'=>'120'];
            if (str_starts_with($path,'/api/files?')) return ['status'=>200,'body'=>'[]'];
            if (!isset($this->pages[$path])) throw new RuntimeException('Unexpected synthetic request: '.$path);
            return ['status'=>200,'body'=>$this->pages[$path]];
        });
    }
}
class BatchActionApi extends MultimediaApi {
    public $created=[];
    public function search($type) { return new MultimediaResponse([$this->site()]); }
    public function read($type,$id) {
        if ($type==='sites') return new MultimediaResponse($this->site());
        return parent::read($type,$id);
    }
    public function create($type,$data) {
        $this->created[]=$data;
        return new MultimediaResponse(new class { public function id() { return 100; } });
    }
    private function site() { return new class {
        public function isPublic() { return false; }
        public function id() { return 1; }
        public function title() { return 'Private site'; }
    }; }
}
class BatchViewRenderer {
    public function escapeHtml($value) { return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
    public function url($route,$params=[]) { return '/admin'; }
    public function pageTitle($title) { return $this->escapeHtml($title); }
    public function render($data) {
        extract($data);
        ob_start();
        include __DIR__.'/../view/express-exhibit-importer/admin/index/index.phtml';
        return ob_get_clean();
    }
}
function multimediaController(array $localMedia,array $records=[]) {
    $item=new MultimediaItem(700);
    $media=[];
    foreach ($localMedia as [$id,$source,$mime]) $media[]=new MultimediaMedia($id,$source,$item,$mime);
    $item->setMedia($media);
    $controller=new MultimediaController(new MultimediaDatabase(),new MultimediaApi($item));
    $controller->records=$records;
    return [$controller,$item];
}
function directPdfController($sourceUrl,array $localRows,array $mappingRows,array $remoteFiles,array $localMedia) {
    $item=new MultimediaItem(700);
    $media=[];
    foreach ($localMedia as [$id,$source,$mime]) $media[]=new MultimediaMedia($id,$source,$item,$mime);
    $item->setMedia($media);
    $database=new MultimediaDatabase();
    $database->localPdfCandidates=$localRows;
    $database->pdfMappings=$mappingRows;
    $controller=new MultimediaController($database,new MultimediaApi($item));
    $controller->records=$remoteFiles;
    $controller->html='<h1>Direct synthetic PDF</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file-text"><div class="exhibit-items left"><div class="exhibit-item"><iframe title="Direct synthetic PDF" src="'.htmlspecialchars($sourceUrl,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'"></iframe><div class="exhibit-item-caption">Direct PDF caption and attribution.</div></div><div class="exhibit-item"><iframe title="Synthetic Internet Archive video" src="https://archive.org/embed/synthetic-mixed-video"></iframe><div class="exhibit-item-caption">Mixed video caption.</div></div></div><p>Mixed PDF/video narrative in source order.</p></div></div>';
    return [$controller,$item,$database];
}
function multimediaPlan($controller,$html=null,$equivalentChoices=[]) {
    if ($html!==null) $controller->html=$html;
    elseif (empty($controller->html)) $controller->html=file_get_contents(__DIR__.'/fixtures/pdf-archive-media.html');
    $preview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($controller,'example.omeka.net','/exhibits/show/synthetic/multimedia','https://example.omeka.net');
    return [$preview,(new ReflectionMethod(IndexController::class,'plan'))->invoke($controller,$preview,$equivalentChoices)];
}
function pdfRecord($mime='application/pdf',$filename='synthetic-document.pdf',$url='https://example.omeka.net/files/original/synthetic-document.pdf',$item=42,$id=901) {
    return ['id'=>$id,'item'=>['id'=>$item],'mime_type'=>$mime,'original_filename'=>$filename,'file_urls'=>['original'=>$url]];
}
class ObjectFixtureDatabase extends MultimediaDatabase {
    public $filenameCandidates=[];
    public $candidateMappings=[];
    public $candidateOwners=[];
    public function fetchAllAssociative($sql,$params) {
        if (str_contains($sql,'FROM media m') && str_contains($sql,'INNER JOIN omekaimport_record r ON r.item_id = m.item_id')) {
            $rows=str_contains($sql,'m.source = ?') ? $this->filenameCandidates : $this->localPdfCandidates;
            $rows=array_values(array_filter($rows,function($row) use ($sql,$params) {
                if (str_contains($sql,'m.source = ?') && (string)($row['source']??'')!==(string)$params[0]) return false;
                $itemId=(int)($row['item_id']??0);
                $mappings=$this->candidateMappings[$itemId]??($this->pdfMappingsById[$itemId]??$this->pdfMappings);
                $remoteIds=[];
                foreach ($mappings as $mapping) if (isset($mapping['remote_id'])) $remoteIds[(int)$mapping['remote_id']]=true;
                if (count($remoteIds)!==1) return false;
                $remoteId=(int)array_key_first($remoteIds);
                if (str_contains($sql,'? IS NULL') && $params[5]!==null && (int)$params[5]!==$remoteId) return false;
                $owners=$this->candidateOwners[$remoteId]??($this->itemMappingsById[$remoteId]??$this->itemMappings??[['item_id'=>700]]);
                $ownerIds=[];
                foreach ($owners as $owner) if (isset($owner['item_id'])) $ownerIds[(int)$owner['item_id']]=true;
                return count($ownerIds)===1 && isset($ownerIds[$itemId]);
            }));
            if (str_contains($sql,'ORDER BY CASE WHEN')) {
                $hints=array_slice($params,16);
                $matchesHint=static function($row) use ($hints) {
                    $source=strtolower((string)($row['source']??''));
                    foreach ($hints as $hint) {
                        $hint=strtolower((string)$hint);
                        if ($hint!=='' && ($source===$hint || str_ends_with($source,$hint))) return true;
                    }
                    return false;
                };
                usort($rows,static fn($left,$right)=>($matchesHint($left)?0:1)<=>($matchesHint($right)?0:1) ?: ((int)$left['media_id']<=>(int)$right['media_id']));
                return array_slice($rows,0,9);
            }
            return $rows;
        }
        if (str_contains($sql,'r.item_id = ?') && isset($this->candidateMappings[$params[0]])) return $this->candidateMappings[$params[0]];
        if (str_contains($sql,'remote_type = ?') && !str_contains($sql,'r.item_id = ?')) {
            if (isset($this->candidateOwners[$params[3]])) return $this->candidateOwners[$params[3]];
            return isset($params[3]) && in_array($params[3],[110,109,108],true) ? [['item_id'=>600+$params[3]]] : [];
        }
        return parent::fetchAllAssociative($sql,$params);
    }
}
class ChecksumFixtureMedia extends MultimediaMedia {
    public $fileName;
    public $hash;
    public $length;
    public $original=true;
    public $visibility=true;
    public $metadata=[];
    public $alternateText=null;
    public $language=null;
    public $title=null;
    public function filename() { return $this->fileName; }
    public function originalUrl() { return 'https://local.example/files/original/'.$this->fileName; }
    public function sha256() { return $this->hash; }
    public function size() { return $this->length; }
    public function hasOriginal() { return $this->original; }
    public function isPublic() { return $this->visibility; }
    public function mediaData() { return $this->metadata; }
    public function altText() { return $this->alternateText; }
    public function altTextResolved() { return $this->alternateText; }
    public function lang() { return $this->language; }
    public function displayTitle() { return $this->title??$this->source(); }
}
class ObjectFixtureApi {
    public $items=[];
    public function read($type,$id) {
        if ($type!=='items' || !isset($this->items[$id])) throw new RuntimeException('Unexpected local item lookup.');
        return new MultimediaResponse($this->items[$id]);
    }
}
class ObjectFixtureController extends MultimediaBatchController {
    public $recordsByItem=[];
    public $simulatePdfRequestBudget=false;
    protected function document($host,$path,&$resolvedPath=null) {
        if ($this->pages) return parent::document($host,$path,$resolvedPath);
        $resolvedPath=$path;
        $doc=new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8">'.$this->html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
        return $doc;
    }
    protected function fileApiPage($host,$path) {
        if ($this->simulatePdfRequestBudget && (new ReflectionProperty(IndexController::class,'pdfFallbackActive'))->getValue($this)) {
            (new ReflectionMethod(IndexController::class,'pdfFallbackRequestBudget'))->invoke($this);
        }
        $this->queries[]=$path;
        if ($this->rateLimited) throw new \ExpressExhibitImporter\Controller\SourceRateLimitException('HTTP 429');
        if (!preg_match('~^/api/files\?item=(\d+)&page=1&per_page=50$~D',$path,$match) || !isset($this->recordsByItem[(int)$match[1]])) throw new RuntimeException('Unexpected synthetic Files API request.');
        return $this->recordsByItem[(int)$match[1]];
    }
}
function objectFixtureController() {
    $pdf='https://storage.example.invalid/archive/files/album.pdf';
    $db=new ObjectFixtureDatabase();
    $db->localPdfCandidates=[['media_id'=>1903,'item_id'=>700,'source'=>$pdf,'media_type'=>'application/pdf']];
    $db->pdfMappings=[['remote_id'=>42]];
    $api=new ObjectFixtureApi();
    $item=new MultimediaItem(700);
    $item->setMedia([new MultimediaMedia(1903,$pdf,$item,'application/pdf')]);
    $api->items[700]=$item;
    $controller=new ObjectFixtureController($db,$api);
    $controller->recordsByItem[42]=[pdfRecord('application/pdf',$pdf,$pdf,42,901)];
    foreach ([110,109,108] as $id) {
        $item=new MultimediaItem(600+$id);
        $original='https://example.omeka.net/files/original/'.$id.'.jpg';
        $item->setMedia([new MultimediaMedia(2000+$id,$original,$item,'image/jpeg')]);
        $api->items[$item->id()]=$item;
        $controller->recordsByItem[$id]=[['id'=>3000+$id,'item'=>['id'=>$id],'original_filename'=>$original,'file_urls'=>['original'=>$original,'thumbnail'=>'https://example.omeka.net/files/thumbnails/'.$id.'.jpg']]];
    }
    $controller->html=file_get_contents(__DIR__.'/fixtures/pdf-object-gallery.html');
    return [$controller,$db,$api];
}
function checksumFixtureController($root,$bytes) {
    [$controller,$db,$api]=objectFixtureController();
    $pdf='https://storage.example.invalid/archive/files/album.pdf';
    $filename='Synthetic album.pdf';
    $db->localPdfCandidates=[];
    $db->filenameCandidates=[['media_id'=>1903,'item_id'=>700,'source'=>$filename,'media_type'=>'application/pdf']];
    $db->candidateMappings[700]=[['remote_id'=>42]];
    $db->candidateOwners[42]=[['item_id'=>700]];
    $media=new ChecksumFixtureMedia(1903,$filename,$api->items[700],'application/pdf');
    $media->fileName='synthetic.pdf'; $media->hash=hash('sha256',$bytes); $media->length=strlen($bytes);
    $api->items[700]->setMedia([$media]);
    $controller->recordsByItem[42]=[array_merge(pdfRecord('application/pdf',$filename,$pdf,42,901),['stored'=>true,'size'=>strlen($bytes),'authentication'=>hash('md5',$bytes)])];
    (new ReflectionProperty(IndexController::class,'fileStore'))->setValue($controller,new \Omeka\File\Store\Local($root));
    return [$controller,$db,$api,$media];
}
function iframeFilenameFixture($root,$bytes,$fixture,$filename,$remoteId,$fileId,$mediaId,$hash) {
    [$controller,$db,$api]=checksumFixtureController($root,$bytes);
    $controller->html=file_get_contents(__DIR__.'/fixtures/'.$fixture);
    $controller->recordsByItem=[];
    $db->localPdfCandidates=[];
    for ($index=0;$index<11;$index++) {
        $itemId=800+$index; $otherRemoteId=8000+$index; $otherMediaId=1800+$index;
        $otherName='unrelated-'.$index.'.pdf';
        $item=new MultimediaItem($itemId);
        $media=new ChecksumFixtureMedia($otherMediaId,$otherName,$item,'application/pdf');
        $media->fileName='synthetic.pdf'; $media->hash=hash('sha256',$bytes); $media->length=strlen($bytes);
        $item->setMedia([$media]); $api->items[$itemId]=$item;
        $db->localPdfCandidates[]=['media_id'=>$otherMediaId,'item_id'=>$itemId,'source'=>$otherName,'media_type'=>'application/pdf'];
        $db->candidateMappings[$itemId]=[['remote_id'=>$otherRemoteId]];
        $db->candidateOwners[$otherRemoteId]=[['item_id'=>$itemId]];
        $controller->recordsByItem[$otherRemoteId]=[array_merge(
            pdfRecord('application/pdf',$otherName,'https://d1y502jg6fpugt.cloudfront.net/27281/archive/files/other-'.$index.'.pdf',$otherRemoteId,3000+$index),
            ['stored'=>true,'size'=>strlen($bytes),'authentication'=>hash('md5',$bytes)]
        )];
    }
    $media=new ChecksumFixtureMedia($mediaId,$filename,$api->items[700],'application/pdf');
    $media->fileName='synthetic.pdf'; $media->hash=hash('sha256',$bytes); $media->length=strlen($bytes);
    $api->items[700]->setMedia([$media]);
    $db->localPdfCandidates[]=['media_id'=>$mediaId,'item_id'=>700,'source'=>$filename,'media_type'=>'application/pdf'];
    $db->candidateMappings[700]=[['remote_id'=>$remoteId]];
    $db->candidateOwners[$remoteId]=[['item_id'=>700]];
    $controller->recordsByItem[$remoteId]=[array_merge(
        pdfRecord('application/pdf',$filename,'https://d1y502jg6fpugt.cloudfront.net/27281/archive/files/'.$hash.'.pdf?X-Amz-Signature=ROTATED',$remoteId,$fileId),
        ['stored'=>true,'size'=>strlen($bytes),'authentication'=>hash('md5',$bytes)]
    )];
    return [$controller,$db,$api,$media];
}
function checksumImageRecord($id,$filename,$bytes,$thumbnail,$original,$mime='image/png',$item=42) {
    return [
        'id'=>$id,'item'=>['id'=>$item],'mime_type'=>$mime,'original_filename'=>$filename,
        'stored'=>true,'size'=>strlen($bytes),'authentication'=>hash('md5',$bytes),
        'file_urls'=>['thumbnail'=>$thumbnail,'original'=>$original],
    ];
}
function checksumImageController(array $records,array $mediaSpecs,string $localBytes,array $captions=[]) {
    $root=tempnam(sys_get_temp_dir(),'eei-image-equivalent-');
    if ($root===false || !unlink($root) || !mkdir($root) || !mkdir($root.'/original')) throw new RuntimeException('Cannot create isolated image checksum fixture.');
    if (file_put_contents($root.'/original/equivalent.png',$localBytes)!==strlen($localBytes)) throw new RuntimeException('Cannot write isolated image checksum fixture.');
    $database=new ObjectFixtureDatabase();
    $database->candidateMappings[700]=[['remote_id'=>42]];
    $database->candidateOwners[42]=[['item_id'=>700]];
    $api=new ObjectFixtureApi();
    $item=new MultimediaItem(700);
    $media=[];
    foreach ($mediaSpecs as $spec) {
        $local=new ChecksumFixtureMedia($spec['id'],$spec['source'],$item,$spec['mime']??'image/png');
        $local->fileName='equivalent.png';
        $local->hash=hash('sha256',$localBytes);
        $local->length=strlen($localBytes);
        $local->visibility=$spec['public']??true;
        $local->metadata=$spec['metadata']??[];
        $local->alternateText=$spec['alt']??null;
        $local->language=$spec['language']??null;
        $local->title=$spec['title']??$spec['source'];
        $media[]=$local;
    }
    $item->setMedia($media);
    $api->items[700]=$item;
    $controller=new MultimediaController($database,$api);
    $controller->records=$records;
    (new ReflectionProperty(IndexController::class,'fileStore'))->setValue($controller,new \Omeka\File\Store\Local($root));
    $attachments='';
    foreach ($records as $index=>$record) {
        $caption=$captions[$index]??'Archival caption '.($index+1).'.';
        $attachments.='<div class="exhibit-item"><a class="download-file" href="/exhibits/show/synthetic/item/42"><img class="full" src="'.htmlspecialchars($record['file_urls']['thumbnail'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'" alt="Archival image '.($index+1).'"></a><div class="exhibit-item-caption">'.htmlspecialchars($caption,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</div></div>';
    }
    $controller->html='<h1>Archival image test</h1><div id="exhibit-blocks"><div class="exhibit-block layout-gallery"><div class="exhibit-items left fullsize captions-center">'.$attachments.'</div><p>Archival narrative.</p></div></div>';
    return [$controller,$root,$database,$api,$item];
}
function cleanupChecksumImageRoot($root) {
    if (is_file($root.'/original/equivalent.png')) unlink($root.'/original/equivalent.png');
    if (is_dir($root.'/original')) rmdir($root.'/original');
    if (is_dir($root)) rmdir($root);
}

$archive=IndexController::validateEmbedUrl('https://archive.org/embed/synthetic-video-identifier');
multimediaCheck($archive['valid'] && $archive['provider']==='Internet Archive video','exact Internet Archive video URL validates');
foreach ([
    'https://www.archive.org/embed/synthetic-video-identifier',
    'https://archive.org.evil.invalid/embed/synthetic-video-identifier',
    'http://archive.org/embed/synthetic-video-identifier',
    'https://archive.org/embed/../other',
    'https://archive.org/embed/synthetic-video-identifier?token=synthetic-secret',
    'https://archive.org/details/synthetic-video-identifier',
] as $url) multimediaCheck(!IndexController::validateEmbedUrl($url)['valid'],'unsafe or unsupported Archive URL is rejected: '.$url);

$pdfViewer='https://example.omeka.net/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file=https%3A%2F%2Fexample.omeka.net%2Ffiles%2Foriginal%2Fsynthetic-document.pdf';
$describePdf=new ReflectionMethod(IndexController::class,'describePdfViewer');
multimediaCheck($describePdf->invoke(null,$pdfViewer,'example.omeka.net')['valid'],'supported PdfEmbed viewer extracts an original PDF URL');
$localizedViewer=str_replace('.pdf','.pdf#locale=fr-FR',$pdfViewer);
multimediaCheck($describePdf->invoke(null,$localizedViewer,'example.omeka.net')['valid'],'PdfEmbed locale fragment is allowed without changing the PDF source identity');
foreach ([
    'https://evil.example/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file=https%3A%2F%2Fexample.omeka.net%2Ffiles%2Foriginal%2Fsynthetic-document.pdf',
    'http://example.omeka.net/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file=https%3A%2F%2Fexample.omeka.net%2Ffiles%2Foriginal%2Fsynthetic-document.pdf',
    'https://example.omeka.net/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file=https%3A%2F%2Fexample.omeka.net%2Ffiles%2Foriginal%2Fsynthetic-document.pdf&download=1',
    'https://example.omeka.net/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file=https%3A%2F%2Fexample.omeka.net%2Ffiles%2Foriginal%2Fsynthetic-document.pdf&file=https%3A%2F%2Fexample.omeka.net%2Ffiles%2Foriginal%2Fother.pdf',
    'https://example.omeka.net/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file=https%3A%2F%2Fexample.omeka.net%2Ffiles%2Foriginal%2Fsynthetic-document.jpg',
    'https://example.omeka.net:443/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file=https%3A%2F%2Fexample.omeka.net%2Ffiles%2Foriginal%2Fsynthetic-document.pdf',
    'https://user@example.omeka.net/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file=https%3A%2F%2Fexample.omeka.net%2Ffiles%2Foriginal%2Fsynthetic-document.pdf',
    'https://example.omeka.net/plugins/PdfEmbed/other/viewer.html?file=https%3A%2F%2Fexample.omeka.net%2Ffiles%2Foriginal%2Fsynthetic-document.pdf',
    'https://example.omeka.net/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file=%2Ffiles%2Foriginal%2Fsynthetic-document.pdf',
    'https://example.omeka.net/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file=https%3A%2F%2Fexample.omeka.net%2Ffiles%2Foriginal%2F%252e%252e%2Fsynthetic-document.pdf',
] as $url) multimediaCheck(!$describePdf->invoke(null,$url,'example.omeka.net')['valid'],'unsafe PdfEmbed URL is rejected: '.$url);
$externalPdfViewer='https://example.omeka.net/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file=https%3A%2F%2Fstorage.example.invalid%2Fhistoric%2Fproposal.pdf';
multimediaCheck($describePdf->invoke(null,$externalPdfViewer,'example.omeka.net')['valid'],'approved local PDF viewer may reference a historical external PDF URL without fetching it');
$describePdfEmbed=new ReflectionMethod(IndexController::class,'describePdfEmbed');
$pdfPageUrl='https://example.omeka.net/exhibits/show/synthetic/proposal';
$protocolRelativePdf='//storage.example.invalid/historic/path/original-proposal.pdf?X-Amz-Signature=synthetic-secret&X-Amz-Date=synthetic-date#page=3';
$normalizedProtocolRelative=$describePdfEmbed->invoke(null,$protocolRelativePdf,'example.omeka.net',$pdfPageUrl);
multimediaCheck($normalizedProtocolRelative['valid'] && $normalizedProtocolRelative['source_identity']==='https://storage.example.invalid/historic/path/original-proposal.pdf','protocol-relative direct PDF URLs normalize to HTTPS, omit temporary signing data, and strip a safe page fragment');
$relativePdf=$describePdfEmbed->invoke(null,'/files/original/synthetic-document.pdf','example.omeka.net',$pdfPageUrl);
multimediaCheck($relativePdf['valid'] && $relativePdf['source_identity']==='https://example.omeka.net/files/original/synthetic-document.pdf','root-relative direct PDF URLs resolve against the selected HTTPS source host');
$sameOriginPdf='https://example.omeka.net/files/original/synthetic-document.pdf';
$sameOriginRow=['media_id'=>1905,'item_id'=>700,'source'=>$sameOriginPdf,'media_type'=>'application/pdf'];
[$relativeController]=directPdfController('/files/original/synthetic-document.pdf',[$sameOriginRow],[['remote_id'=>42]],[pdfRecord('application/pdf',$sameOriginPdf,$sameOriginPdf,42,909)],[[1905,$sameOriginPdf,'application/pdf']]);
[,$relativePlan]=multimediaPlan($relativeController);
multimediaCheck($relativePlan['media_resolutions'][0]['media_id']===1905,'root-relative direct PDF references resolve and match existing source-host Omeka media');
$pageRelativePdf=$describePdfEmbed->invoke(null,'../../files/original/synthetic-document.pdf','example.omeka.net',$pdfPageUrl);
multimediaCheck(!$pageRelativePdf['valid'] && $pageRelativePdf['candidate'] && str_contains($pageRelativePdf['reason'],'could not be safely resolved'),'path traversal in relative PDF references is diagnosed and rejected');
$portPdf=$describePdfEmbed->invoke(null,'https://storage.example.invalid:8443/historic/proposal.pdf','example.omeka.net',$pdfPageUrl);
multimediaCheck(!$portPdf['valid'] && str_contains($portPdf['reason'],'Explicit ports'),'explicit PDF source ports remain rejected with a stage-specific diagnostic');
$badFragmentPdf=$describePdfEmbed->invoke(null,'https://storage.example.invalid/historic/proposal.pdf#javascript:alert(1)','example.omeka.net',$pdfPageUrl);
multimediaCheck(!$badFragmentPdf['valid'] && $badFragmentPdf['stage']==='fragment validation','nonstandard PDF fragments are not accepted');
$doubleEncodedViewer='https://example.omeka.net/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file='.rawurlencode(rawurlencode('https://storage.example.invalid/historic/proposal.pdf'));
$doubleEncodedPdf=$describePdfEmbed->invoke(null,$doubleEncodedViewer,'example.omeka.net',$pdfPageUrl);
multimediaCheck(!$doubleEncodedPdf['valid'] && $doubleEncodedPdf['candidate'] && $doubleEncodedPdf['stage']==='PDF viewer file parameter','nested double-encoded viewer URLs are rejected at the viewer-parameter stage');

$record=pdfRecord();
[$controller]=multimediaController([[1901,'https://example.omeka.net/files/original/synthetic-document.pdf','application/pdf']],[$record]);
[$preview,$plan]=multimediaPlan($controller);
multimediaCheck(count($preview['blocks'][0]['attachments'])===1 && $preview['blocks'][0]['attachments'][0]['type']==='pdf','PDF viewer is extracted as a PDF attachment');
multimediaCheck($preview['embeds'] && count($preview['embeds'])===1 && $preview['embeds'][0]['provider']==='Internet Archive video','Internet Archive video remains a separately detected external embed');
multimediaCheck(!str_contains($preview['blocks'][0]['html'],'PdfEmbed') && !str_contains($preview['blocks'][0]['html'],'synthetic-document.pdf'),'obsolete viewer URL and document URL are omitted from extracted preview HTML');
multimediaCheck($plan['requires_embed_review'],'Internet Archive video requires administrator approval');
$mediaBlocks=array_values(array_filter($plan['blocks'],fn($block)=>$block['o:layout']==='media'));
multimediaCheck(count($mediaBlocks)===1 && $mediaBlocks[0]['o:attachment'][0]['o:media']['o:id']===1901,'native Omeka media attachment uses the exact local PDF');
multimediaCheck($mediaBlocks[0]['o:attachment'][0]['o:caption']==='Synthetic document caption and attribution.','PDF caption and attribution are attached to the PDF occurrence');
multimediaCheck($plan['media_resolutions'][0]['type']==='pdf' && $plan['media_resolutions'][0]['method']==='Exact embedded PDF URL match via Classic file metadata','PDF resolution diagnostics identify the media type and exact match');
$html=implode("\n",array_map(fn($block)=>$block['o:layout']==='html'?$block['o:data']['html']:'',$plan['blocks']));
multimediaCheck(str_contains($html,'https://archive.org/embed/synthetic-video-identifier') && str_contains($html,'Open Synthetic Internet Archive video'),'video uses a descriptive external link fallback');
multimediaCheck(str_contains($html,'Synthetic video caption.'),'video caption is preserved with its individual media occurrence');
multimediaCheck(str_contains($html,'Synthetic multimedia narrative remains in source order.'),'narrative content is preserved alongside attachments');
multimediaCheck(!preg_match('~<iframe\b|pdf-embed-js|PdfEmbed~i',$html),'neither PDF viewer nor arbitrary iframe is migrated');

$signedHtml=str_replace(
    'files%2Foriginal%2Fsynthetic-document.pdf',
    'files%2Foriginal%2Fsynthetic-document.pdf%3Fsignature%3Dsynthetic-expiring-token',
    file_get_contents(__DIR__.'/fixtures/pdf-archive-media.html')
);
[$signedController]=multimediaController([[1901,'https://example.omeka.net/files/original/synthetic-document.pdf','application/pdf']],[$record]);
[$signedPreview,$signedPlan]=multimediaPlan($signedController,$signedHtml);
multimediaCheck($signedPlan['media_resolutions'][0]['media_id']===1901,'temporary PDF signing query is ignored only for exact matching existing local media');
multimediaCheck(!str_contains(json_encode($signedPreview),'synthetic-expiring-token'),'temporary PDF credentials are not exposed in preview output');

$historicalPdf='https://storage.example.invalid/historic/path/original-proposal.pdf';
$cloudFront='https://d1234567890.cloudfront.net/current-storage-name.pdf';
$historicalRecord=pdfRecord('application/pdf',$historicalPdf,$cloudFront,42,902);
$historicalLocalRow=['media_id'=>1903,'item_id'=>700,'source'=>$historicalPdf,'media_type'=>'application/pdf'];
[$directController]=directPdfController(
    $historicalPdf,
    [$historicalLocalRow],
    [['remote_id'=>42]],
    [$historicalRecord],
    [[1903,$historicalPdf,'application/pdf']]
);
[$directPreview,$directPlan]=multimediaPlan($directController);
[$limitedPdf,$limitedPdfItem]=directPdfController($historicalPdf,[$historicalLocalRow],[['remote_id'=>42]],[$historicalRecord],[[1903,$historicalPdf,'application/pdf']]);
$limitedPdf->rateLimited=true;
foreach ([
    fn()=>(new ReflectionMethod(IndexController::class,'resolvePdfMedia'))->invoke($limitedPdf,'example.omeka.net',42,$historicalPdf,$limitedPdfItem),
    fn()=>multimediaPlan($limitedPdf),
] as $attempt) {
    try { $attempt(); throw new RuntimeException('Expected PDF rate limit'); }
    catch (\ExpressExhibitImporter\Controller\SourceRateLimitException $e) { multimediaCheck(str_contains($e->getMessage(),'429'),'PDF media resolution preserves the rate-limit failure'); }
}
$protocolRelativeRecord=pdfRecord('application/pdf',$historicalPdf,'https://d1234567890.cloudfront.net/current-storage-name.pdf',42,908);
[$protocolRelativeController]=directPdfController($protocolRelativePdf,[$historicalLocalRow],[['remote_id'=>42]],[$protocolRelativeRecord],[[1903,$historicalPdf,'application/pdf']]);
[$protocolRelativePreview,$protocolRelativePlan]=multimediaPlan($protocolRelativeController);
multimediaCheck($protocolRelativePreview['blocks'][0]['attachments'][0]['type']==='pdf' && $protocolRelativePlan['media_resolutions'][0]['media_id']===1903 && count($protocolRelativeController->queries)===1,'protocol-relative direct PDF extraction reaches exact mapped-file resolution during preflight');
$directMedia=array_values(array_filter($directPlan['blocks'],fn($block)=>$block['o:layout']==='media'));
multimediaCheck(count($directPreview['blocks'][0]['attachments'])===1 && $directPreview['blocks'][0]['attachments'][0]['id']===null,'direct PDF URL is recognized without an explicit item link');
multimediaCheck($directMedia[0]['o:attachment'][0]['o:item']['o:id']===700 && $directMedia[0]['o:attachment'][0]['o:media']['o:id']===1903,'historical direct PDF source resolves through mapped existing local media');
multimediaCheck($directPlan['media_resolutions'][0]===['type'=>'pdf','remote_item_id'=>42,'local_item_id'=>700,'media_id'=>1903,'method'=>'Exact embedded PDF URL match via Classic original_filename'],'direct PDF resolution records source item, local item, media, and exact matching method');
multimediaCheck($directController->queries===['/api/files?item=42&page=1&per_page=50'],'PDF resolution uses only the validated source Files API transport and never fetches the external PDF URL');
multimediaCheck($directMedia[0]['o:attachment'][0]['o:caption']==='Direct PDF caption and attribution.','direct PDF caption remains associated with the native media attachment');
$directHtml=implode("\n",array_map(fn($block)=>$block['o:layout']==='html'?$block['o:data']['html']:'',$directPlan['blocks']));
multimediaCheck(str_contains($directHtml,'https://archive.org/embed/synthetic-mixed-video') && str_contains($directHtml,'Mixed video caption.') && str_contains($directHtml,'Mixed PDF/video narrative in source order.'),'mixed direct PDF, Internet Archive video, captions, and narrative are preserved without unresolved multimedia errors');
multimediaCheck(!str_contains($directHtml,'historic/path/original-proposal.pdf') && !str_contains($directHtml,'cloudfront.net'),'historical or expiring PDF URLs are never emitted in page HTML');
$credentialBearingHtml='<h1>Entity encoded synthetic PDF</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file-text"><div class="exhibit-items"><div class="exhibit-item"><iframe title="Historical proposal" src="//storage.example.invalid/historic/path/original-proposal.pdf?X-Amz-Signature=synthetic-secret&amp;X-Amz-Date=synthetic-date#page=3"></iframe><div class="exhibit-item-caption">Entity encoded caption.</div></div></div><p>Entity encoded narrative.</p></div></div>';
[$entityController]=directPdfController($historicalPdf,[$historicalLocalRow],[['remote_id'=>42]],[$historicalRecord],[[1903,$historicalPdf,'application/pdf']]);
[$entityPreview,$entityPlan]=multimediaPlan($entityController,$credentialBearingHtml);
multimediaCheck($entityPreview['blocks'][0]['attachments'][0]['type']==='pdf' && $entityPlan['media_resolutions'][0]['media_id']===1903,'DOM-decoded HTML entities and nested signed query values do not prevent exact direct PDF resolution');
multimediaCheck(!str_contains(json_encode($entityPreview),'synthetic-secret') && !str_contains(json_encode($entityPlan),'synthetic-secret'),'PDF signing credentials are absent from preview and planned output');
$fileUrlsMatch=pdfRecord('application/pdf','legacy-upload-label',$cloudFront,42,905);
$fileUrlsMatch['file_urls']['original']=$historicalPdf;
[$fileUrlsController]=directPdfController($historicalPdf,[$historicalLocalRow],[['remote_id'=>42]],[$fileUrlsMatch],[[1903,$historicalPdf,'application/pdf']]);
[, $fileUrlsPlan]=multimediaPlan($fileUrlsController);
multimediaCheck(str_contains($fileUrlsPlan['media_resolutions'][0]['method'],'file_urls.original'),'exact Classic file_urls.original identity resolves even when original_filename is not a URL');
$viewerWithoutItemLink='https://example.omeka.net/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file='.rawurlencode($historicalPdf);
[$viewerController]=directPdfController($historicalPdf,[$historicalLocalRow],[['remote_id'=>42]],[$historicalRecord],[[1903,$historicalPdf,'application/pdf']]);
$viewerController->html='<h1>Viewer without item link</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file-text"><iframe title="Historical proposal" src="'.htmlspecialchars($viewerWithoutItemLink,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'"></iframe><div class="exhibit-item-caption">Viewer PDF caption.</div><p>Viewer PDF narrative.</p></div></div>';
[$viewerPreview,$viewerPlan]=multimediaPlan($viewerController);
multimediaCheck($viewerPreview['blocks'][0]['attachments'][0]['id']===null && $viewerPlan['media_resolutions'][0]['media_id']===1903,'PdfEmbed viewer without an explicit item link resolves the exact existing local PDF');

$titlePdf='https://synthetic-bucket.s3.amazonaws.com/historical/proposal.pdf';
$viewerPdf='https://synthetic.cloudfront.net/files/current.pdf';
$titleRow=['media_id'=>1906,'item_id'=>700,'source'=>$titlePdf,'media_type'=>'application/pdf'];
$titleRecord=pdfRecord('application/pdf',$titlePdf,$viewerPdf,42,910);
$titleFixture=file_get_contents(__DIR__.'/fixtures/pdf-viewer-historical-title.html');
[$titleController,,$titleDatabase]=directPdfController($viewerPdf,[$titleRow],[['remote_id'=>42]],[$titleRecord],[[1906,$titlePdf,'application/pdf']]);
[$titlePreview,$titlePlan]=multimediaPlan($titleController,$titleFixture);
multimediaCheck($titlePreview['blocks'][0]['attachments'][0]['historical_source']===$titlePdf && $titlePreview['blocks'][0]['attachments'][0]['src']===$viewerPdf,'relative viewer extracts the historical title and decoded current PDF identities');
multimediaCheck($titlePlan['media_resolutions'][0]===['type'=>'pdf','remote_item_id'=>42,'local_item_id'=>700,'media_id'=>1906,'method'=>'Exact historical title and viewer URL match via Classic original_filename and file_urls.original'],'historical title and current viewer identities select the native local PDF');
multimediaCheck($titleController->queries===['/api/files?item=42&page=1&per_page=50'],'title matching queries only the mapped item Files API and never fetches either PDF');
$mappingQueries=array_values(array_filter($titleDatabase->queries,fn($query)=>str_contains($query[0],'r.item_id = ?')));
multimediaCheck(count($mappingQueries)===1 && $mappingQueries[0][1]===[700,'https://example.omeka.net/api','https://example.omeka.net/api/','item'],'historical title mapping lookup is restricted to the selected source endpoint and local parent');
multimediaCheck(!str_contains(json_encode($titlePreview),'synthetic-secret') && !str_contains(json_encode($titlePlan),'synthetic-secret') && !str_contains(json_encode($titlePreview),'synthetic-key'),'signed viewer credentials never appear in preview or output');
$titleMedia=array_values(array_filter($titlePlan['blocks'],fn($block)=>$block['o:layout']==='media'));
multimediaCheck($titleMedia[0]['o:attachment'][0]['o:caption']==='Synthetic PDF caption and attribution.','historical title matching preserves the caption');
$batchItem=new MultimediaItem(700);
$batchItem->setMedia([new MultimediaMedia(1906,$titlePdf,$batchItem,'application/pdf')]);
$batchDatabase=new MultimediaDatabase();
$batchDatabase->localPdfCandidates=[$titleRow];
$batchDatabase->pdfMappings=[['remote_id'=>42]];
$batchController=new MultimediaBatchController($batchDatabase,new MultimediaApi($batchItem));
$batchController->records=[$titleRecord];
$batchController->pages=[
    '/exhibits/show/synthetic'=>'<h1>Synthetic exhibit</h1><div id="content"><p>Exhibit introduction.</p><a href="/exhibits/show/synthetic/proposal">Proposal</a></div>',
    '/exhibits/show/synthetic/proposal'=>$titleFixture,
];
$batchPlan=(new ReflectionMethod(IndexController::class,'batchPlan'))->invoke($batchController,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
multimediaCheck(!$batchPlan['blocked'] && $batchPlan['rows'][1]['media_resolutions'][0]['media_id']===1906,'batch preflight resolves the historical-title viewer to the existing native PDF');

$titleCases=[
    ['missing historical metadata',[pdfRecord('application/pdf','proposal.pdf',$viewerPdf,42,911)],'missing'],
    ['different viewer metadata',[pdfRecord('application/pdf',$titlePdf,'https://synthetic.cloudfront.net/files/other.pdf',42,912)],'missing'],
    ['identities on separate files',[pdfRecord('application/pdf',$titlePdf,'https://synthetic.cloudfront.net/files/other.pdf',42,913),pdfRecord('application/pdf','other.pdf',$viewerPdf,42,914)],'missing'],
    ['ambiguous historical identity',[$titleRecord,pdfRecord('application/pdf',$titlePdf,'https://synthetic.cloudfront.net/files/other.pdf',42,915)],'ambiguous'],
    ['ambiguous viewer identity',[$titleRecord,pdfRecord('application/pdf','other.pdf',$viewerPdf,42,916)],'ambiguous'],
    ['incorrect remote MIME',[pdfRecord('image/jpeg',$titlePdf,$viewerPdf,42,917)],'missing'],
    ['incorrect remote ownership',[pdfRecord('application/pdf',$titlePdf,$viewerPdf,99,918)],'missing'],
];
$conflictingOriginals=$titleRecord;
$conflictingOriginals['file_urls']['original']=[$viewerPdf,'https://synthetic.cloudfront.net/files/other.pdf'];
$titleCases[]=['conflicting original URLs on one file',[$conflictingOriginals],'ambiguous'];
foreach ($titleCases as [$label,$records,$status]) {
    [$caseController]=directPdfController($viewerPdf,[$titleRow],[['remote_id'=>42]],$records,[[1906,$titlePdf,'application/pdf']]);
    multimediaFailure(fn()=>multimediaPlan($caseController,$titleFixture),$status,'historical title matching blocks '.$label);
}
[$titleMissingMapping]=directPdfController($viewerPdf,[$titleRow],[],[$titleRecord],[[1906,$titlePdf,'application/pdf']]);
multimediaFailure(fn()=>multimediaPlan($titleMissingMapping,$titleFixture),'missing','historical title matching requires a source-endpoint mapping');
multimediaCheck($titleMissingMapping->queries===[],'missing mapping prevents remote file lookups');
[$titleAmbiguousMapping]=directPdfController($viewerPdf,[$titleRow],[['remote_id'=>42],['remote_id'=>43]],[$titleRecord],[[1906,$titlePdf,'application/pdf']]);
multimediaFailure(fn()=>multimediaPlan($titleAmbiguousMapping,$titleFixture),'ambiguous','historical title matching requires a unique source-endpoint mapping');
[$titleAmbiguousLocal]=directPdfController($viewerPdf,[$titleRow,['media_id'=>1907,'item_id'=>701,'source'=>$titlePdf,'media_type'=>'application/pdf']],[['remote_id'=>42]],[$titleRecord],[[1906,$titlePdf,'application/pdf']]);
multimediaFailure(fn()=>multimediaPlan($titleAmbiguousLocal,$titleFixture),'ambiguous','historical title matching requires a unique local PDF source');
[$titleBadMime]=directPdfController($viewerPdf,[array_merge($titleRow,['media_type'=>'image/jpeg'])],[['remote_id'=>42]],[$titleRecord],[[1906,$titlePdf,'image/jpeg']]);
multimediaFailure(fn()=>multimediaPlan($titleBadMime,$titleFixture),'missing','historical title matching requires local PDF MIME');
[$titleBadOwner,$titleItem]=directPdfController($viewerPdf,[$titleRow],[['remote_id'=>42]],[$titleRecord],[[1906,$titlePdf,'application/pdf']]);
$titleItem->setMedia([new MultimediaMedia(1906,$titlePdf,new MultimediaItem(999),'application/pdf')]);
try {
    multimediaPlan($titleBadOwner,$titleFixture);
    throw new RuntimeException('FAIL: wrong local owner was accepted');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'ownership'),'historical title matching verifies local media ownership');
}
[$titleLinkedMismatch]=directPdfController($viewerPdf,[$titleRow],[['remote_id'=>42]],[$titleRecord],[[1906,$titlePdf,'application/pdf']]);
$mismatchedItemFixture=str_replace('<iframe title=','<a href="/items/show/43">Other item</a><iframe title=',$titleFixture);
multimediaFailure(fn()=>multimediaPlan($titleLinkedMismatch,$mismatchedItemFixture),'missing','an item link contradicting the historical source mapping blocks matching');
[$badTitleController]=directPdfController($viewerPdf,[$titleRow],[['remote_id'=>42]],[$titleRecord],[[1906,$titlePdf,'application/pdf']]);
$badTitleFixture=str_replace($titlePdf,'https://user:synthetic-secret@synthetic-bucket.s3.amazonaws.com/historical/proposal.pdf',$titleFixture);
try {
    multimediaPlan($badTitleController,$badTitleFixture);
    throw new RuntimeException('FAIL: unsafe historical title was accepted');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'invalid historical source URL') && !str_contains($e->getMessage(),'synthetic-secret'),'invalid title is blocked without disclosing credentials');
}
multimediaCheck(!$describePdfEmbed->invoke(null,'https://user:synthetic-secret@synthetic.cloudfront.net/files/current.pdf#page=2','example.omeka.net',$pdfPageUrl)['valid'],'fragment normalization cannot discard URL credentials');

[$wrongEndpointController]=directPdfController($historicalPdf,[$historicalLocalRow],[],[$historicalRecord],[[1903,$historicalPdf,'application/pdf']]);
try {
    multimediaPlan($wrongEndpointController);
    throw new RuntimeException('FAIL: wrong source endpoint mapping was accepted');
} catch (MediaResolutionException $e) {
    multimediaCheck($e->status==='missing' && str_contains($e->getMessage(),'selected source endpoint'),'mapping from a different Classic Importer endpoint is not used');
}
$ambiguousLocalRow=['media_id'=>1904,'item_id'=>701,'source'=>$historicalPdf,'media_type'=>'application/pdf'];
[$ambiguousDirectController]=directPdfController($historicalPdf,[$historicalLocalRow,$ambiguousLocalRow],[['remote_id'=>42]],[$historicalRecord],[[1903,$historicalPdf,'application/pdf']]);
multimediaFailure(fn()=>multimediaPlan($ambiguousDirectController),'ambiguous','multiple exact local source matches block direct PDF resolution');
$ambiguousRemote=pdfRecord('application/pdf',$historicalPdf,$cloudFront,42,903);
[$ambiguousRemoteController]=directPdfController($historicalPdf,[$historicalLocalRow],[['remote_id'=>42]],[$historicalRecord,$ambiguousRemote],[[1903,$historicalPdf,'application/pdf']]);
multimediaFailure(fn()=>multimediaPlan($ambiguousRemoteController),'ambiguous','multiple exact remote file identities block direct PDF resolution');
[$filenameOnlyController]=directPdfController(
    $historicalPdf,
    [$historicalLocalRow],
    [['remote_id'=>42]],
    [pdfRecord('application/pdf','original-proposal.pdf',$cloudFront,42,906)],
    [[1903,$historicalPdf,'application/pdf']]
);
multimediaFailure(fn()=>multimediaPlan($filenameOnlyController),'missing','matching basename without an exact remote URL identity is rejected');
[$badMimeDirectController]=directPdfController($historicalPdf,[$historicalLocalRow],[['remote_id'=>42]],[pdfRecord('image/jpeg',$historicalPdf,$cloudFront,42,904)],[[1903,$historicalPdf,'application/pdf']]);
multimediaFailure(fn()=>multimediaPlan($badMimeDirectController),'missing','non-PDF direct remote file metadata blocks matching');
[$badOwnerDirectController]=directPdfController($historicalPdf,[$historicalLocalRow],[['remote_id'=>42]],[pdfRecord('application/pdf',$historicalPdf,$cloudFront,99,907)],[[1903,$historicalPdf,'application/pdf']]);
multimediaFailure(fn()=>multimediaPlan($badOwnerDirectController),'missing','direct PDF remote file ownership must match the selected mapped item');
$unsupportedDirectMixed=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$unsupportedDirectMixed->html='<h1>Rejected mixed media</h1><div id="exhibit-blocks"><div class="exhibit-block layout-gallery"><div class="exhibit-items"><div class="exhibit-item"><iframe title="Ported PDF" src="https://storage.example.invalid:8443/historic/proposal.pdf?token=synthetic-secret"></iframe><div class="exhibit-item-caption">PDF caption.</div></div><div class="exhibit-item"><iframe title="Valid archive video" src="https://archive.org/embed/synthetic-video"></iframe><div class="exhibit-item-caption">Video caption.</div></div></div><p>Mixed narrative.</p></div></div>';
$mixedDiagnosticPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($unsupportedDirectMixed,'example.omeka.net','/exhibits/show/synthetic/rejected-mixed','https://example.omeka.net');
multimediaCheck(count($mixedDiagnosticPreview['blocks'][0]['images'])===0 && count($mixedDiagnosticPreview['blocks'][0]['embeds'])===2,'mixed non-image attachments are classified without requiring image elements');
try {
    (new ReflectionMethod(IndexController::class,'plan'))->invoke($unsupportedDirectMixed,$mixedDiagnosticPreview);
    throw new RuntimeException('FAIL: unsupported mixed PDF was ignored');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'Direct PDF recognition failed at PDF source validation') && str_contains($e->getMessage(),'Explicit ports') && !str_contains($e->getMessage(),'synthetic-secret'),'mixed-media preflight reports the exact safe PDF recognition stage instead of the generic missing-image error');
}
[$videoOnlyController]=multimediaController([],[]);
$videoOnly=$videoOnlyController;
$videoOnly->html='<h1>Video only</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file-text"><iframe title="Synthetic Internet Archive video" src="https://archive.org/embed/synthetic-video-identifier"></iframe><p>Video-only narrative.</p></div></div>';
$videoPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($videoOnly,'example.omeka.net','/exhibits/show/synthetic/video','https://example.omeka.net');
$videoPlan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($videoOnly,$videoPreview);
multimediaCheck(!array_filter($videoPlan['blocks'],fn($block)=>$block['o:layout']==='media'),'valid video-only file-text blocks do not create an empty Omeka media block');
multimediaCheck(str_contains(implode(' ',array_column(array_map(fn($block)=>$block['o:layout']==='html'?$block['o:data']:['html'=>''],$videoPlan['blocks']),'html')),'Video-only narrative.'),'file-text blocks with a valid external video and no images are supported');
$galleryOnly=$videoOnly;
$galleryOnly->html='<h1>Video gallery</h1><div id="exhibit-blocks"><div class="exhibit-block layout-gallery"><div class="exhibit-items gallery"><iframe title="Gallery video" src="https://archive.org/embed/synthetic-gallery-video"></iframe><div class="exhibit-item-caption">Gallery video caption.</div></div><p>Gallery video narrative.</p></div></div>';
$galleryPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($galleryOnly,'example.omeka.net','/exhibits/show/synthetic/video-gallery','https://example.omeka.net');
$galleryPlan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($galleryOnly,$galleryPreview);
$galleryHtml=implode("\n",array_map(fn($block)=>$block['o:layout']==='html'?$block['o:data']['html']:'',$galleryPlan['blocks']));
multimediaCheck(!array_filter($galleryPlan['blocks'],fn($block)=>$block['o:layout']==='media'),'recognized Internet Archive gallery does not produce an unresolved or empty media attachment');
multimediaCheck(str_contains($galleryHtml,'Open Gallery video') && str_contains($galleryHtml,'Gallery video caption.') && str_contains($galleryHtml,'Gallery video narrative.'),'Internet Archive gallery fallback preserves caption and narrative content');
$timelineOnly=$videoOnly;
$timelineOnly->html='<h1>Timeline only</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file-text"><iframe title="Synthetic timeline" src="https://cdn.knightlab.com/libs/timeline3/latest/embed/index.html?source=1SyntheticTimelineSourceID"></iframe><p>Timeline-only narrative.</p></div></div>';
$timelinePreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($timelineOnly,'example.omeka.net','/exhibits/show/synthetic/timeline','https://example.omeka.net');
$timelinePlan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($timelineOnly,$timelinePreview);
multimediaCheck($timelinePlan['requires_embed_review'] && !array_filter($timelinePlan['blocks'],fn($block)=>$block['o:layout']==='media'),'TimelineJS-only file-text content retains the reviewed fallback without an empty media block');
$orderedVideos=$videoOnly;
$orderedVideos->html='<h1>Ordered videos</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file-text"><iframe title="First video" src="https://archive.org/embed/synthetic-first-video"></iframe><div class="exhibit-item-caption">First video caption.</div><iframe title="Second video" src="https://archive.org/embed/synthetic-second-video"></iframe><div class="exhibit-item-caption">Second video caption.</div><p>Ordered video narrative.</p></div></div>';
$orderedPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($orderedVideos,'example.omeka.net','/exhibits/show/synthetic/ordered','https://example.omeka.net');
$orderedPlan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($orderedVideos,$orderedPreview);
$orderedHtml=implode("\n",array_map(fn($block)=>$block['o:layout']==='html'?$block['o:data']['html']:'',$orderedPlan['blocks']));
multimediaCheck(strpos($orderedHtml,'synthetic-first-video')<strpos($orderedHtml,'synthetic-second-video'),'multiple external video fallbacks retain source order');
multimediaCheck(strpos($orderedHtml,'First video caption.')<strpos($orderedHtml,'Second video caption.'),'individual video captions retain source order');

$attachmentless=$videoOnly;
$attachmentless->html='<h1>Text-only attachment layout</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file-text"><div class="exhibit-items left"></div><p>Text-only narrative is preserved.</p></div></div>';
$attachmentlessPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($attachmentless,'example.omeka.net','/exhibits/show/synthetic/text-only','https://example.omeka.net');
$attachmentlessPlan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($attachmentless,$attachmentlessPreview);
$attachmentlessHtml=implode("\n",array_map(fn($block)=>$block['o:layout']==='html'?$block['o:data']['html']:'',$attachmentlessPlan['blocks']));
multimediaCheck(str_contains($attachmentlessHtml,'Text-only narrative is preserved.') && !array_filter($attachmentlessPlan['blocks'],fn($block)=>$block['o:layout']==='media'),'text-bearing file-text blocks with empty attachment containers preserve narrative without media resolution');
$emptyGallery=$videoOnly;
$emptyGallery->html='<h1>Text-only gallery layout</h1><div id="exhibit-blocks"><div class="exhibit-block layout-gallery"><div class="exhibit-items gallery"></div><p>Gallery narrative is preserved.</p></div></div>';
$emptyGalleryPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($emptyGallery,'example.omeka.net','/exhibits/show/synthetic/empty-gallery','https://example.omeka.net');
$emptyGalleryPlan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($emptyGallery,$emptyGalleryPreview);
multimediaCheck(str_contains(implode("\n",array_map(fn($block)=>$block['o:layout']==='html'?$block['o:data']['html']:'',$emptyGalleryPlan['blocks'])),'Gallery narrative is preserved.'),'empty gallery attachment containers do not require media');
$emptyTrailingBlock=$videoOnly;
$emptyTrailingBlock->html='<h1>Mixed blocks</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file-text"><p>Substantive narrative remains.</p></div><div class="exhibit-block layout-file-text"><div class="exhibit-items left fullsize captions-center"></div></div></div>';
$emptyTrailingPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($emptyTrailingBlock,'example.omeka.net','/exhibits/show/synthetic/empty-trailing','https://example.omeka.net');
$emptyTrailingPlan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($emptyTrailingBlock,$emptyTrailingPreview);
multimediaCheck(count($emptyTrailingPlan['blocks'])===2 && count($emptyTrailingPlan['warnings'])>0 && str_contains(implode(' ',$emptyTrailingPlan['warnings']),'Block 2 (layout "exhibit-block layout-file-text"; attachment types: none detected): Empty source block was omitted'),'empty blocks after substantive blocks are omitted with block-specific diagnostics');
$videoTextVideo=$videoOnly;
$videoTextVideo->html='<h1>Video text video</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file-text"><div class="exhibit-items left fullsize captions-center"></div><p><iframe title="First video" src="https://archive.org/embed/synthetic-first"></iframe></p></div><div class="exhibit-block layout-file-text"><div class="exhibit-items left fullsize captions-center"></div><p>Intervening narrative remains.</p></div><div class="exhibit-block layout-file-text"><div class="exhibit-items left fullsize captions-center"></div><p><iframe title="Second video" src="https://archive.org/embed/synthetic-second"></iframe></p></div></div>';
$videoTextVideoPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($videoTextVideo,'example.omeka.net','/exhibits/show/synthetic/video-text-video','https://example.omeka.net');
$videoTextVideoPlan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($videoTextVideo,$videoTextVideoPreview);
$videoTextVideoHtml=implode("\n",array_map(fn($block)=>$block['o:layout']==='html'?$block['o:data']['html']:'',$videoTextVideoPlan['blocks']));
multimediaCheck(strpos($videoTextVideoHtml,'synthetic-first')<strpos($videoTextVideoHtml,'Intervening narrative remains.') && strpos($videoTextVideoHtml,'Intervening narrative remains.')<strpos($videoTextVideoHtml,'synthetic-second'),'empty attachment containers preserve the reviewed video-text-video source sequence');
$emptyPage=$videoOnly;
$emptyPage->html='<h1>Empty page</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file-text"><div class="exhibit-items left"></div></div></div>';
$emptyPagePreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($emptyPage,'example.omeka.net','/exhibits/show/synthetic/empty','https://example.omeka.net');
$emptyPagePlan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($emptyPage,$emptyPagePreview);
multimediaCheck($emptyPagePreview['empty_source'] && $emptyPagePlan['requires_empty_page_review'] && count($emptyPagePlan['blocks'])===1 && $emptyPagePlan['blocks'][0]['o:layout']==='pageTitle','attachmentless structurally empty blocks require explicit title-only-page approval');
$emptySourceController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$emptySourceController->html=file_get_contents(__DIR__.'/fixtures/empty-exhibit-blocks.html');
$emptySourcePreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($emptySourceController,'example.omeka.net','/exhibits/show/synthetic/bibliography','https://example.omeka.net');
$emptySourcePlan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($emptySourceController,$emptySourcePreview);
multimediaCheck($emptySourcePreview['empty_source'] && $emptySourcePlan['requires_empty_page_review'] && count($emptySourcePlan['blocks'])===1 && $emptySourcePlan['blocks'][0]['o:layout']==='pageTitle','structurally empty source containers produce a title-only plan that requires explicit administrator approval');
$notActuallyEmptyController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$notActuallyEmptyController->html='<h1>Extraction failure</h1><div id="exhibit-blocks"><script>unsupported source content</script></div>';
$notActuallyEmptyPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($notActuallyEmptyController,'example.omeka.net','/exhibits/show/synthetic/not-empty','https://example.omeka.net');
multimediaCheck(!$notActuallyEmptyPreview['empty_source'],'unsupported source content is not classified as a genuinely empty exhibit container');
$outsideContentController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$outsideContentController->html='<h1>Extraction failure</h1><div id="content">Narrative outside the block container<div id="exhibit-blocks"></div></div>';
$outsideContentPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($outsideContentController,'example.omeka.net','/exhibits/show/synthetic/outside-content','https://example.omeka.net');
multimediaCheck(!$outsideContentPreview['empty_source'],'text outside an empty exhibit container is not mistaken for a genuinely empty source page');
$outsideRootController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$outsideRootController->html='<h1>Extraction failure</h1><div id="exhibit-blocks"></div><p>Unextracted narrative</p>';
$outsideRootPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($outsideRootController,'example.omeka.net','/exhibits/show/synthetic/outside-root','https://example.omeka.net');
multimediaCheck(!$outsideRootPreview['empty_source'],'content outside the recognized wrapper is not mistaken for a genuinely empty source page');
$diagnosticController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$diagnosticController->html='<h1>Signed URL review</h1><div id="exhibit-blocks"><div class="exhibit-block layout-text"><p><a href="https://assets.example.invalid/document.pdf?X-Amz-Signature=synthetic-secret&amp;X-Amz-Date=synthetic-date">Document</a></p><img src="https://assets.example.invalid/image.jpg?token=synthetic-secret" srcset="https://assets.example.invalid/image-large.jpg?signature=synthetic-secret 2x" style="background:url(https://assets.example.invalid/bg.jpg?token=synthetic-secret)" alt="Example"></div></div>';
$diagnosticPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($diagnosticController,'example.omeka.net','/exhibits/show/synthetic/diagnostics','https://example.omeka.net');
multimediaCheck(!str_contains($diagnosticPreview['blocks'][0]['diagnostic_html'],'synthetic-secret') && !str_contains(json_encode($diagnosticPreview['blocks'][0]['links']),'synthetic-secret') && !str_contains(json_encode($diagnosticPreview['blocks'][0]['images']),'synthetic-secret'),'admin-preview link, image and extracted HTML diagnostics omit signed query strings');
$diagnosticBatch=new MultimediaBatchController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$diagnosticBatch->pages['/exhibits/show/synthetic']='<h1>Synthetic exhibit</h1><div id="content"><p>Exhibition introduction.</p><a href="/exhibits/show/synthetic/signed">Signed page</a></div>';
$diagnosticBatch->pages['/exhibits/show/synthetic/signed']='<h1>Signed page</h1><div id="exhibit-blocks"><div class="exhibit-block layout-text"><p><a href="https://assets.example.invalid/document.pdf?X-Amz-Signature=synthetic-secret">Document</a></p></div></div>';
$diagnosticBatchPlan=(new ReflectionMethod(IndexController::class,'batchPlan'))->invoke($diagnosticBatch,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
$signedBatchRow=$diagnosticBatchPlan['rows'][1];
multimediaCheck(!str_contains(json_encode(array_map(fn($block)=>[$block['diagnostic_html']??null,array_map(fn($attachment)=>$attachment['diagnostic_caption']??null,$block['o:attachment']??[])],$signedBatchRow['diagnostic_blocks'])),'synthetic-secret'),'batch diagnostics redact signed query strings');
multimediaCheck(str_contains(json_encode($signedBatchRow['plan']['blocks']),'synthetic-secret'),'planned page links retain their source query');
$captionBlocks=[['o:layout'=>'media','o:attachment'=>[['o:item'=>['o:id'=>700],'o:media'=>['o:id'=>1],'o:caption'=>'<a href="https://assets.example.invalid/file?signature=synthetic-secret">Caption</a>']]]];
$captionDiagnostics=(new ReflectionMethod(IndexController::class,'diagnosticBlocks'))->invoke(null,$captionBlocks);
multimediaCheck(isset($captionDiagnostics[0]['o:attachment'][0]['diagnostic_caption']) && !str_contains($captionDiagnostics[0]['o:attachment'][0]['diagnostic_caption'],'synthetic-secret'),'batch attachment captions have redacted diagnostic copies');
multimediaCheck(str_contains($captionDiagnostics[0]['o:attachment'][0]['o:caption'],'synthetic-secret'),'diagnostic caption redaction preserves planned content');
$volatileBatch=new MultimediaBatchController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$volatileBatch->pages['/exhibits/show/synthetic']=$diagnosticBatch->pages['/exhibits/show/synthetic'];
$volatileBatch->pages['/exhibits/show/synthetic/signed']='<h1>Signed page</h1><div id="exhibit-blocks"><div class="exhibit-block layout-text"><p>Preserved narrative.</p><iframe title="Unsupported content" src="https://unsupported.example.invalid/embed?width=200&amp;signature=first"></iframe></div></div>';
$runVolatile=fn($site=1)=>(new ReflectionMethod(IndexController::class,'batchPlan'))->invoke($volatileBatch,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',$site);
$firstVolatile=$runVolatile();
$volatileBatch->pages['/exhibits/show/synthetic/signed']=str_replace('signature=first','signature=second',$volatileBatch->pages['/exhibits/show/synthetic/signed']);
$secondVolatile=$runVolatile();
multimediaCheck(!$firstVolatile['blocked'] && !$secondVolatile['blocked'] && $firstVolatile['requires_embed_review'] && $firstVolatile['fingerprint']===$secondVolatile['fingerprint'],'unsupported embed signing rotation does not alter the batch fingerprint or review requirement');
$volatileBatch->pages['/exhibits/show/synthetic/signed']=str_replace('width=200','width=201',$volatileBatch->pages['/exhibits/show/synthetic/signed']);
multimediaCheck($runVolatile()['fingerprint']!==$firstVolatile['fingerprint'],'non-signature embed changes still change the fingerprint');
multimediaCheck($runVolatile(2)['fingerprint']!==$runVolatile()['fingerprint'],'destination site changes still change the fingerprint');
$volatileBatch->pages['/exhibits/show/synthetic/signed']=str_replace('signature=second','token=one&amp;signature=second',$volatileBatch->pages['/exhibits/show/synthetic/signed']);
$tokenFingerprint=$runVolatile()['fingerprint'];
$volatileBatch->pages['/exhibits/show/synthetic/signed']=str_replace('token=one','token=two',$volatileBatch->pages['/exhibits/show/synthetic/signed']);
multimediaCheck($runVolatile()['fingerprint']!==$tokenFingerprint,'unrecognized query parameters remain fingerprinted even on a signed unsupported embed');
$signedLinkBefore=$diagnosticBatchPlan['fingerprint'];
$diagnosticBatch->pages['/exhibits/show/synthetic/signed']=str_replace('synthetic-secret','different-secret',$diagnosticBatch->pages['/exhibits/show/synthetic/signed']);
$signedLinkAfter=(new ReflectionMethod(IndexController::class,'batchPlan'))->invoke($diagnosticBatch,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
multimediaCheck($signedLinkBefore!==$signedLinkAfter['fingerprint'],'changes to a persisted signed hyperlink still require a fresh review');
$captionPreviewController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$captionPreviewController->html='<h1>Caption</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file-text"><div class="exhibit-items"><div class="exhibit-item"><a href="/items/show/42"><img src="/files/example.jpg" alt="Example"></a><div class="exhibit-item-caption"><a href="https://assets.example.invalid/file?signature=synthetic-secret">Caption</a></div></div></div></div></div>';
$captionPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($captionPreviewController,'example.omeka.net','/exhibits/show/synthetic/caption','https://example.omeka.net');
$previewCaption=$captionPreview['blocks'][0]['attachments'][0];
multimediaCheck(str_contains($previewCaption['caption'],'synthetic-secret') && !str_contains($previewCaption['diagnostic_caption'],'synthetic-secret'),'single-page preview has a redacted diagnostic caption while retaining source content');
[$captionMediaController,$captionItem]=multimediaController([[1,'example.jpg','image/jpeg']]);
$captionBatch=new MultimediaBatchController(new MultimediaDatabase(),new MultimediaApi($captionItem));
$captionBatch->pages['/exhibits/show/synthetic']=$diagnosticBatch->pages['/exhibits/show/synthetic'];
$captionBatch->pages['/exhibits/show/synthetic/signed']=$captionPreviewController->html;
$captionBatchPlan=(new ReflectionMethod(IndexController::class,'batchPlan'))->invoke($captionBatch,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
multimediaCheck(!$captionBatchPlan['blocked'] && str_contains(json_encode($captionBatchPlan['rows'][1]['plan']['blocks']),'synthetic-secret'),'caption source links remain in the planned batch');
$captionBatch->pages['/exhibits/show/synthetic/signed']=str_replace('/files/example.jpg','/files/example.jpg?signature=first',$captionBatch->pages['/exhibits/show/synthetic/signed']);
$galleryFirst=(new ReflectionMethod(IndexController::class,'batchPlan'))->invoke($captionBatch,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
$captionBatch->pages['/exhibits/show/synthetic/signed']=str_replace('signature=first','signature=second',$captionBatch->pages['/exhibits/show/synthetic/signed']);
$gallerySecond=(new ReflectionMethod(IndexController::class,'batchPlan'))->invoke($captionBatch,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
multimediaCheck(!$galleryFirst['blocked'] && $galleryFirst['fingerprint']===$gallerySecond['fingerprint'],'rotating thumbnail signatures do not change a successfully resolved batch plan');
[, $otherCaptionItem]=multimediaController([[2,'example.jpg','image/jpeg']]);
$captionBatchOther=new MultimediaBatchController(new MultimediaDatabase(),new MultimediaApi($otherCaptionItem));
$captionBatchOther->pages=$captionBatch->pages;
$changedMedia=(new ReflectionMethod(IndexController::class,'batchPlan'))->invoke($captionBatchOther,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
multimediaCheck(!$changedMedia['blocked'] && $changedMedia['fingerprint']!==$gallerySecond['fingerprint'],'changing the selected local media still changes the batch fingerprint');
$actionDb=new MultimediaDatabase();
$actionApi=new BatchActionApi(new MultimediaItem(700));
$action=new BatchActionController($actionDb,$actionApi);
$action->pages=$volatileBatch->pages;
$action->input=new BatchActionParams();
$action->input->query=['source'=>'https://example.omeka.net','exhibit'=>'/exhibits/show/synthetic','mode'=>'batch','site_id'=>1];
$review=$action->indexAction()->data;
multimediaCheck(!$review['error'] && $review['batch']['requires_embed_review'],'initial batch preflight requests embed approval');
$previewView=$review;
$previewView['mode']='preview';
$previewView['preview']=$captionPreview;
$previewView['plan']=null;
multimediaCheck(!str_contains((new BatchViewRenderer())->render($previewView),'synthetic-secret'),'rendered single-page diagnostics do not expose caption URL queries');
$batchView=$review;
$batchView['batch']=$captionBatchPlan;
multimediaCheck(!str_contains((new BatchViewRenderer())->render($batchView),'synthetic-secret'),'rendered batch diagnostics do not expose caption URL queries');
$action->isPost=true;
$action->input->query['mode']='batch-create';
$action->input->post=['site_id'=>1,'token'=>$review['token'],'confirm'=>'yes','fingerprint'=>$review['batch']['fingerprint']];
$missingApproval=$action->indexAction()->data;
multimediaCheck(str_contains($missingApproval['error'],'explicitly approve') && !$actionApi->created,'creation still requires explicit embed approval');
$action->input->post['review_embeds']='yes';
$action->input->post['fingerprint']=str_repeat('0',64);
$changed=$action->indexAction()->data;
multimediaCheck(str_contains($changed['error'],'Preflight changed') && !$actionApi->created,'a changed fingerprint prevents creation with a distinct error');
$action->input->post['fingerprint']=$review['batch']['fingerprint'];
$actionDb->conflict=true;
$blocked=$action->indexAction()->data;
multimediaCheck(str_contains($blocked['error'],'now blocked') && str_contains($blocked['batch']['rows'][0]['error'],'Destination slug already exists') && !$actionApi->created,'a newly conflicting slug blocks creation without overwriting existing pages');
$blockedHtml=(new BatchViewRenderer())->render($blocked);
multimediaCheck(str_contains($blockedHtml,'Destination slug already exists') && !str_contains($blockedHtml,'Create exhibition pages</button>'),'creation-stage blocked reasons are displayed without another creation form');
$actionDb->conflict=false;
$action->pages['/exhibits/show/synthetic/signed']=str_replace('signature=second','signature=third',$action->pages['/exhibits/show/synthetic/signed']);
$createdAction=$action->indexAction()->data;
multimediaCheck(!$createdAction['error'] && count($actionApi->created)===2 && count($createdAction['batchCreated'])===2,'a reviewed batch can be created after unsupported embed signing rotates');

\Laminas\Session\Container::$values=[];
[, $transportItem]=multimediaController([[1,'example.jpg','image/jpeg']]);
$transportApi=new BatchActionApi($transportItem);
$transportAction=new TransportBatchActionController(new MultimediaDatabase(),$transportApi);
$transportAction->input=new BatchActionParams();
$transportAction->input->query=['source'=>'https://example.omeka.net','exhibit'=>'/exhibits/show/synthetic','mode'=>'batch','site_id'=>1];
$transportRoot='/exhibits/show/synthetic'; $transportPage=$transportRoot.'/first'; $transportLast=$transportRoot.'/last';
$transportAction->pages=[
    $transportRoot=>'<h1>Exhibit</h1><div id="content"><p>Introduction.</p><a href="'.$transportPage.'">First</a><a href="'.$transportLast.'">Last</a></div>',
    $transportPage=>$captionPreviewController->html,
    $transportLast=>'<h1>Last</h1><div id="exhibit-blocks"><div class="exhibit-block layout-text"><p>Original text.</p></div></div>',
];
$transportReview=$transportAction->indexAction()->data;
multimediaCheck(!$transportReview['error'] && !$transportReview['batch']['blocked'] && count(array_filter($transportAction->requests,fn($p)=>$p===$transportRoot))===1,'preflight fetches the landing page once and uses its cached response for preview');
$transportAction->isPost=true;
$transportAction->input->query['mode']='batch-create';
$transportAction->input->post=['site_id'=>1,'token'=>$transportReview['token'],'confirm'=>'yes','fingerprint'=>$transportReview['batch']['fingerprint']];
$transportAction->pages[$transportLast]=str_replace('Original text.','Changed text.',$transportAction->pages[$transportLast]);
$transportAction->requests=[];
$fresh=$transportAction->indexAction()->data;
multimediaCheck(str_contains($fresh['error'],'Preflight changed') && in_array($transportLast,$transportAction->requests,true) && !$transportApi->created,'creation fetches fresh content and rejects a changed fingerprint');
$transportAction->pages[$transportLast]=str_replace('Changed text.','Original text.',$transportAction->pages[$transportLast]);
$transportAction->rateLimitedPath='/api/files?item=42&page=1&per_page=50';
$transportAction->requests=[];
$limited=$transportAction->indexAction()->data;
multimediaCheck(str_contains($limited['error'],'HTTP 429') && end($transportAction->requests)===$transportAction->rateLimitedPath && !in_array($transportLast,$transportAction->requests,true) && !$transportApi->created,'creation-stage media 429 stops later page requests and creates nothing');
$limitedHtml=(new BatchViewRenderer())->render($limited);
multimediaCheck(str_contains($limitedHtml,'role="alert"') && str_contains($limitedHtml,'120 seconds') && !str_contains($limitedHtml,'Create exhibition pages</button>'),'rate limit and retry guidance are prominent without a creation form');
$transportAction->requests=[];
$cooldown=$transportAction->indexAction()->data;
multimediaCheck(str_contains($cooldown['error'],'HTTP 429') && !$transportAction->requests && !$transportApi->created,'future Retry-After prevents repeat requests in the administrator session');
$rateLimits=\Laminas\Session\Container::$values['sourceRateLimits'];
$rateLimits['example.omeka.net']['until']=time()-1;
\Laminas\Session\Container::$values['sourceRateLimits']=$rateLimits;
$transportAction->rateLimitedPath=null;
$transportAction->input->query['mode']='batch';
$transportAction->isPost=false;
$afterCooldown=$transportAction->indexAction()->data;
multimediaCheck(!$afterCooldown['error'] && !$afterCooldown['batch']['blocked'] && $transportAction->requests,'after cooldown a new preflight makes fresh requests');
$transportAction->rateLimitedPath=$transportPage;
$transportAction->requests=[];
$limitedPreflight=$transportAction->indexAction()->data;
multimediaCheck(str_contains($limitedPreflight['error'],'HTTP 429') && end($transportAction->requests)===$transportPage && !in_array($transportLast,$transportAction->requests,true) && !$transportApi->created,'preflight page 429 stops remaining page requests');
\Laminas\Session\Container::$values=[];

$batchEmptyController=new MultimediaBatchController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$batchEmptyController->pages['/exhibits/show/synthetic']='<h1>Synthetic exhibit</h1><div id="content"><p>Exhibition introduction.</p><a href="/exhibits/show/synthetic/bibliography">Bibliography</a></div>';
$batchEmptyController->pages['/exhibits/show/synthetic/bibliography']=$emptySourceController->html;
$batchEmptyPlan=(new ReflectionMethod(IndexController::class,'batchPlan'))->invoke($batchEmptyController,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
multimediaCheck(!$batchEmptyPlan['blocked'] && $batchEmptyPlan['requires_empty_page_review'] && $batchEmptyPlan['rows'][1]['plan']['requires_empty_page_review'],'batch preflight preserves a genuinely empty child page but requires separate administrator approval');
$chromeController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$chromeController->html=file_get_contents(__DIR__.'/fixtures/empty-exhibit-blocks-chrome.html');
$chromePreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($chromeController,'example.omeka.net','/exhibits/show/synthetic/bibliography','https://example.omeka.net');
$chromePlan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($chromeController,$chromePreview);
multimediaCheck($chromePreview['empty_source'] && $chromePlan['requires_empty_page_review'] && count($chromePlan['blocks'])===1,'empty container surrounded by standard Exhibit Builder chrome is a genuine empty page requiring approval');
$batchChrome=new MultimediaBatchController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$batchChrome->pages['/exhibits/show/synthetic']='<h1>Synthetic exhibit</h1><div id="content"><p>Exhibition introduction.</p><a href="/exhibits/show/synthetic/bibliography">Bibliography</a></div>';
$batchChrome->pages['/exhibits/show/synthetic/bibliography']=$chromeController->html;
$batchChromePlan=(new ReflectionMethod(IndexController::class,'batchPlan'))->invoke($batchChrome,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
multimediaCheck(!$batchChromePlan['blocked'] && $batchChromePlan['requires_empty_page_review'],'batch preflight accepts chrome-wrapped empty page with separate approval');
foreach (['<p>Unextracted narrative</p>','<iframe src="https://archive.org/embed/x"></iframe>','<script src="https://cdn.knightlab.com/libs/timeline3/embed.js"></script>','<h2>Other heading</h2>'] as $leak) {
    $leaky=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
    $leaky->html=str_replace('<div id="exhibit-page-navigation">',$leak.'<div id="exhibit-page-navigation">',$chromeController->html);
    $leakyPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($leaky,'example.omeka.net','/exhibits/show/synthetic/leaky','https://example.omeka.net');
    multimediaCheck(!$leakyPreview['empty_source'],'chrome allowance does not hide real content: '.$leak);
}
$mapLayout=$videoOnly;
$mapLayout->html='<h1>Map layout</h1><div id="exhibit-blocks"><div class="exhibit-block layout-unknown-map"><iframe title="Interactive map" src="https://archive.org/embed/synthetic-map"></iframe><p>Map narrative remains available for review.</p></div></div>';
$mapPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($mapLayout,'example.omeka.net','/exhibits/show/synthetic/map','https://example.omeka.net');
try {
    (new ReflectionMethod(IndexController::class,'plan'))->invoke($mapLayout,$mapPreview);
    throw new RuntimeException('FAIL: unsupported map layout was accepted');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'Block 1 (layout "exhibit-block layout-unknown-map"; attachment types: video embed)') && str_contains($e->getMessage(),'Unsupported source layout') && str_contains($e->getMessage(),'manually'),'unsupported interactive layouts remain blocked with block, layout, attachment type, and review reason');
}
$susieGallery=$videoOnly;
$susieGallery->html='<h1>Gallery extraction</h1><div id="exhibit-blocks"><div class="exhibit-block layout-gallery "><div class="gallery captions-center"><div class="exhibit-item exhibit-gallery-item"><a href="/exhibits/show/susie-van-kirk/item/214" class="exhibit-item-link"><img src="https://d1y502jg6fpugt.cloudfront.net/25395/archive/square_thumbnails/synthetic.jpg?signature=synthetic-secret" alt=""></a></div><div class="exhibit-item exhibit-gallery-item"><a href="/exhibits/show/susie-van-kirk/item/215" class="exhibit-item-link"><img src="https://d1y502jg6fpugt.cloudfront.net/25395/archive/square_thumbnails/second.jpg" alt=""></a></div></div></div></div>';
$susieGalleryPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($susieGallery,'example.omeka.net','/exhibits/show/synthetic/gallery','https://example.omeka.net');
multimediaCheck(count($susieGalleryPreview['blocks'][0]['attachments'])===2 && array_column($susieGalleryPreview['blocks'][0]['attachments'],'id')===[214,215] && $susieGalleryPreview['blocks'][0]['settings']===['gallery captions-center'],'Omeka Classic layout-gallery thumbnail anchors are recognized in source order without retaining signed query values');
$mapDatabase=new MultimediaDatabase();
$mapItem=new MultimediaItem(700);
$mapItem->setMedia([
    new MultimediaMedia(701,'https://example.omeka.net/files/original/map-first.jpg',$mapItem,'image/jpeg'),
    new MultimediaMedia(702,'https://example.omeka.net/files/original/map-second.jpg',$mapItem,'image/jpeg'),
]);
$mapController=new MultimediaController($mapDatabase,new MultimediaApi($mapItem),null,null,new MapFixtureManager());
$mapController->recordsByItem=[
    118=>[['id'=>1,'item'=>['id'=>118],'mime_type'=>'image/jpeg','file_urls'=>['thumbnail'=>'https://d1y502jg6fpugt.cloudfront.net/25395/archive/square_thumbnails/synthetic.jpg','original'=>'https://example.omeka.net/files/original/map-first.jpg']]],
    119=>[['id'=>2,'item'=>['id'=>119],'mime_type'=>'image/jpeg','file_urls'=>['thumbnail'=>'https://d1y502jg6fpugt.cloudfront.net/25395/archive/square_thumbnails/second.jpg','original'=>'https://example.omeka.net/files/original/map-second.jpg']]],
];
$mapController->html=file_get_contents(__DIR__.'/fixtures/geolocation-map.html');
$mapPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($mapController,'example.omeka.net','/exhibits/show/archivedevelopment/resources-for-research','https://example.omeka.net');
multimediaCheck(!isset($mapPreview['blocks'][0]['map_error']) && array_column($mapPreview['blocks'][0]['map_locations'],'item_id')===[118,119],'literal map JSON is decoded without executing scripts and distinct items at identical coordinates remain ordered');
multimediaCheck(array_column(array_values(array_filter($mapDatabase->queries,fn($query)=>str_contains($query[0],'remote_type = ?'))),1)===[['https://example.omeka.net/api','https://example.omeka.net/api/','item',118],['https://example.omeka.net/api','https://example.omeka.net/api/','item',119]],'map item mappings are queried only against the selected source Classic Importer endpoint');
multimediaCheck(!str_contains(json_encode($mapPreview),'synthetic-secret') && !str_contains($mapPreview['blocks'][0]['html'],'OmekaMap') && !str_contains($mapPreview['blocks'][0]['html'],'leaflet-container'),'map previews never retain signed thumbnail values, source scripts, or generated Leaflet markup');
multimediaCheck($mapController->queries===[],'map marker thumbnails are never fetched through the Classic Files API');
$sevenMarkers=[];
for ($i=0;$i<7;++$i) {
    $itemId=201+$i;
    $coordinate=$i<3?40:38+$i;
    $href='/exhibits/show/synthetic/item/'.$itemId;
    $sevenMarkers[]=[
        'lat'=>$coordinate,
        'lng'=>-120,
        'html'=>'<div class="geolocation_balloon"><div class="geolocation_balloon_title"><a class="exhibit-item-link" href="'.$href.'">Synthetic marker '.($i+1).'</a></div><a class="exhibit-item-link" href="'.$href.'"><img src="https://example.omeka.net/files/square_thumbnails/synthetic-'.$itemId.'.jpg" alt=""></a></div>',
    ];
}
foreach (["\n","\r\n"] as $lineEnding) {
    $sevenMarkerDoc=new DOMDocument();
    $sevenMarkerDoc->loadHTML('<div><script>'.$lineEnding.'var map_locations = '.json_encode($sevenMarkers,JSON_THROW_ON_ERROR|JSON_HEX_TAG).';'.$lineEnding.'</script></div>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
    $sevenMarkerLocations=(new ReflectionMethod(IndexController::class,'parseMapLocations'))->invoke($mapController,$sevenMarkerDoc->getElementsByTagName('div')->item(0),'example.omeka.net');
    $coordinatePairs=array_map(fn($location)=>$location['lat'].','.$location['lng'],$sevenMarkerLocations);
    multimediaCheck(array_column($sevenMarkerLocations,'item_id')===[201,202,203,204,205,206,207] && count(array_unique($coordinatePairs))===5 && $coordinatePairs[0]===$coordinatePairs[1] && $coordinatePairs[1]===$coordinatePairs[2],'seven synthetic map markers retain source order and all three occurrences at one of five coordinate pairs');
}
$mapPlan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($mapController,$mapPreview);
$mapHtml=implode("\n",array_map(fn($block)=>$block['o:layout']==='html'?$block['o:data']['html']:'',$mapPlan['blocks']));
$mapBlocks=array_values(array_filter($mapPlan['blocks'],fn($block)=>$block['o:layout']==='mappingMap'));
$mapFeatures=json_decode($mapBlocks[0]['o:data']['overlays'][0]['geojson'],true,16,JSON_THROW_ON_ERROR)['features'];
$mapMedia=array_values(array_filter($mapPlan['blocks'],fn($block)=>$block['o:layout']==='media'))[0];
multimediaCheck($mapPlan['requires_embed_review'] && array_column($mapPlan['map_resolutions'],'remote_item_id')===[118,119] && array_column($mapPlan['map_resolutions'],'local_item_id')===[700,700],'map requires administrator approval and verifies each source-specific local item mapping');
multimediaCheck(count($mapBlocks)===1 && array_column(array_column($mapFeatures,'properties'),'title')===['Redwood Park Seminar','Second item at the same location'] && array_column($mapMedia['o:attachment'],'o:media')===[['o:id'=>701],['o:id'=>702]] && str_contains($mapHtml,'Map source narrative remains intact.') && !str_contains(json_encode($mapBlocks),'cloudfront.net'),'native interactive map retains ordered markers and local media without persisting thumbnail URLs');
function syntheticMapGallery($count,$captionCount,$manager=null,$lineEnding="\n") {
    $db=new MultimediaDatabase(); $db->itemMappingsById=[];
    $api=new MapFixtureApi();
    $controller=new MultimediaController($db,$api,null,null,$manager??new MapFixtureManager()); $controller->recordsByItem=[];
    $locations=[]; $gallery=[];
    for ($i=0;$i<$count;++$i) {
        $remote=1001+$i; $local=5001+$i; $mediaId=8001+$i;
        $item=new MultimediaItem($local);
        $original='https://example.omeka.net/files/original/synthetic-'.$remote.'.jpg';
        $thumb='https://example.omeka.net/files/square_thumbnails/synthetic-'.$remote.'.jpg';
        $item->setMedia([new MultimediaMedia($mediaId,$original,$item,'image/jpeg')]);
        $api->items[$local]=$item;
        $db->itemMappingsById[$remote]=[['item_id'=>$local]];
        $controller->recordsByItem[$remote]=[['id'=>9001+$i,'item'=>['id'=>$remote],'mime_type'=>'image/jpeg','file_urls'=>['thumbnail'=>$thumb,'original'=>$original]]];
        $href='/exhibits/show/synthetic/item/'.$remote;
        $caption=$i<$captionCount?'<div class="slide-meta"><div class="exhibit-item-caption"><p>Marker caption '.($i+1).'</p></div></div>':'';
        $locations[]=['lat'=>$i<3?40:38+$i,'lng'=>-120,'html'=>'<div class="geolocation_balloon"><div class="geolocation_balloon_title"><a class="exhibit-item-link" href="'.$href.'">Marker '.($i+1).'</a></div><a class="exhibit-item-link" href="'.$href.'"><img src="'.$thumb.'?Signature=first" alt="Photo '.($i+1).'"></a>'.$caption.'</div>'];
        $gallery[]='<div class="exhibit-item exhibit-gallery-item"><a href="'.$href.'"><img src="'.$thumb.'?Signature=first" alt="Photo '.($i+1).'"></a><div class="slide-meta"><div class="exhibit-item-caption"><p>Gallery caption '.($i+1).'</p></div></div></div>';
    }
    $controller->html='<h1>Synthetic exhibit</h1>'.$lineEnding.'<div id="exhibit-blocks">'.$lineEnding.'<div class="exhibit-block layout-geolocation-map">'.$lineEnding.'<script>'.$lineEnding.'var map_locations = '.json_encode($locations,JSON_THROW_ON_ERROR|JSON_HEX_TAG).';'.$lineEnding.'</script>'.$lineEnding.'<div class="geolocation-map"></div>'.$lineEnding.'</div>'.$lineEnding.'<div class="exhibit-block layout-gallery"><div class="gallery">'.implode($lineEnding,array_reverse($gallery)).'</div></div></div>';
    return [$controller,$locations,$api];
}
function checksumMapGallery($root,$bytes,$count=1) {
    [$controller,$locations,$api]=syntheticMapGallery($count,$count);
    $db=(new ReflectionProperty(IndexController::class,'db'))->getValue($controller);
    $db->pdfMappingsById=[];
    (new ReflectionProperty(IndexController::class,'fileStore'))->setValue($controller,new \Omeka\File\Store\Local($root));
    for ($i=0;$i<$count;++$i) {
        $remote=1001+$i; $local=5001+$i;
        $filename='synthetic-'.$remote.'.jpg';
        $media=new ChecksumFixtureMedia(8001+$i,$filename,$api->items[$local],'image/jpeg');
        $media->fileName='synthetic.jpg'; $media->hash=hash('sha256',$bytes); $media->length=strlen($bytes);
        $api->items[$local]->setMedia([$media]);
        $db->pdfMappingsById[$local]=[['remote_id'=>$remote]];
        $controller->recordsByItem[$remote][0]+= ['original_filename'=>$filename,'stored'=>true,'size'=>strlen($bytes),'authentication'=>md5($bytes)];
    }
    return [$controller,$db,$api];
}
function checksumMixedImageAttachments($root,$bytes,$includeMap=true) {
    $db=new MultimediaDatabase();
    $db->pdfMappingsById=[];
    $db->itemMappingsById=[];
    $api=new MapFixtureApi();
    $controller=new MultimediaController($db,$api,null,null,new MapFixtureManager());
    $controller->recordsByItem=[];
    $rows=[
        [115,5115,6115,'Pomona College QRC.jpe','image/jpeg','pomona.jpg','pomona.jpe'],
        [117,5117,6117,'Queer Resource Center of the Claremont Colleges.png','image/png','claremont.png','claremont.png'],
        [116,5116,6116,'PSU QRC.JPEG','image/jpeg','psu.JPG','psu.JPEG'],
    ];
    $attachments=[];
    foreach ($rows as [$remoteId,$localId,$mediaId,$filename,$mime,$derivative,$original]) {
        $item=new MultimediaItem($localId);
        $media=new ChecksumFixtureMedia($mediaId,$filename,$item,$mime);
        $media->fileName='synthetic.jpg';
        $media->hash=hash('sha256',$bytes);
        $media->length=strlen($bytes);
        $item->setMedia([$media]);
        $api->items[$localId]=$item;
        $db->pdfMappingsById[$localId]=[['remote_id'=>$remoteId]];
        $db->itemMappingsById[$remoteId]=[['item_id'=>$localId]];
        $thumbnail='https://example.omeka.net/files/thumbnails/'.$derivative;
        $originalUrl='https://example.omeka.net/files/original/'.$original;
        $controller->recordsByItem[$remoteId]=[[
            'id'=>9000+$remoteId,
            'item'=>['id'=>$remoteId],
            'mime_type'=>$mime,
            'original_filename'=>$filename,
            'stored'=>true,
            'size'=>strlen($bytes),
            'authentication'=>md5($bytes),
            'file_urls'=>['thumbnail'=>$thumbnail,'original'=>$originalUrl],
        ]];
        $attachments[]='<div class="exhibit-item"><a href="/items/show/'.$remoteId.'"><img src="'.$thumbnail.'?signature=synthetic" alt="Synthetic image"></a><div class="exhibit-item-caption">Caption '.$remoteId.'</div></div>';
    }
    $mapBlock=$includeMap?'<div class="exhibit-block layout-geolocation-map"><script>var map_locations = [];</script><div class="geolocation-map"></div></div>':'';
    $controller->html='<h1>Synthetic exhibit</h1><div id="exhibit-blocks">'.$mapBlock.'<div class="exhibit-block layout-file-text"><div class="exhibit-items left">'.implode('',$attachments).'</div><p>Mixed archival images.</p></div></div>';
    (new ReflectionProperty(IndexController::class,'fileStore'))->setValue($controller,new \Omeka\File\Store\Local($root));
    return [$controller,$db,$api];
}
foreach ([[32,29],[7,4]] as [$count,$captionCount]) {
    $lineFingerprint=null;
    foreach (["\n","\r\n"] as $lineEnding) {
    [$fixtureController,$fixtureLocations]=syntheticMapGallery($count,$captionCount,null,$lineEnding);
    $preview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($fixtureController,'example.omeka.net','/exhibits/show/synthetic/page','https://example.omeka.net');
    $plan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($fixtureController,$preview);
    if ($lineFingerprint!==null) multimediaCheck($lineFingerprint===$plan['fingerprint'],'LF and CRLF map fixtures produce the same planned content');
    $lineFingerprint=$plan['fingerprint'];
    $fixtureMap=array_values(array_filter($plan['blocks'],fn($block)=>$block['o:layout']==='mappingMap'))[0];
    [$fixturePhotos,$fixtureGallery]=array_values(array_filter($plan['blocks'],fn($block)=>$block['o:layout']==='media'));
    $overlay=$fixtureMap['o:data']['overlays'][0];
    $features=json_decode($overlay['geojson'],true,16,JSON_THROW_ON_ERROR)['features'];
    $expectedMedia=range(8001,8000+$count);
    multimediaCheck(array_column(array_column($fixturePhotos['o:attachment'],'o:media'),'o:id')===$expectedMedia && array_column(array_column($fixtureGallery['o:attachment'],'o:media'),'o:id')===array_reverse($expectedMedia),'map photographs and gallery retain independent media order');
    multimediaCheck(count($features)===$count && count(array_unique(array_map(fn($feature)=>implode(',',$feature['geometry']['coordinates']),$features)))===$count-2,'all GeoJSON marker occurrences and overlapping coordinates are preserved');
    multimediaCheck($overlay['type']==='geojson' && $overlay['open'] && $fixtureMap['o:data']['bounds']==='-120,40,-120,'.(37+$count) && empty($fixtureMap['o:attachment']),'native Mapping receives an open page-local overlay with bounds and no shared feature attachments');
    multimediaCheck(count(array_filter(array_column($fixturePhotos['o:attachment'],'o:caption'),fn($caption)=>str_contains($caption,'Marker caption')))===$captionCount && count(array_filter(array_column($fixtureGallery['o:attachment'],'o:caption')))===$count && $features[$captionCount]['properties']['caption']==='','marker and gallery captions are independently preserved, including markers without captions');
    $list=array_values(array_filter($plan['blocks'],fn($block)=>$block['o:layout']==='html' && str_contains($block['o:data']['html'],'Locations in source order')))[0]['o:data']['html'];
    multimediaCheck(substr_count($list,'<li>')===$count && str_contains($list,'requires the Mapping module') && $fixturePhotos['o:data']['layout']==='' && $fixturePhotos['o:data']['show_title_option']==='item_title','an accessible ordered fallback and native local item links accompany every map');
    multimediaCheck(count($fixtureController->queries)===$count,'marker and gallery reuse one Classic Files API request per item');
    multimediaCheck(!str_contains(json_encode($plan),'Signature=') && !str_contains(json_encode($plan),'square_thumbnails'),'signed source thumbnail URLs are never stored in the plan');
    $fixtureController->html=str_replace('Signature=first','Signature=rotated',$fixtureController->html);
    $rotated=(new ReflectionMethod(IndexController::class,'preview'))->invoke($fixtureController,'example.omeka.net','/exhibits/show/synthetic/page','https://example.omeka.net');
    multimediaCheck((new ReflectionMethod(IndexController::class,'plan'))->invoke($fixtureController,$rotated)['fingerprint']===$plan['fingerprint'],'rotating signed query values do not change the map fingerprint');
    }
}
$manager=new MapFixtureManager();
[$fallbackController]=syntheticMapGallery(7,4,$manager);
$activePlan=syntheticMapPlan($fallbackController);
$manager->state='not_active';
$fallbackPlan=syntheticMapPlan($fallbackController);
$fallbackHtml=implode('',array_map(fn($block)=>$block['o:layout']==='html'?$block['o:data']['html']:'',$fallbackPlan['blocks']));
multimediaCheck(!array_filter($fallbackPlan['blocks'],fn($block)=>$block['o:layout']==='mappingMap') && str_contains($fallbackHtml,'Interactive map unavailable during import') && substr_count($fallbackHtml,'<li>')===7 && $activePlan['fingerprint']!==$fallbackPlan['fingerprint'],'inactive Mapping yields a disclosed static fallback and changes the creation fingerprint');
$manager->state='active'; $manager->version='2.4.0';
multimediaCheck(!array_filter(syntheticMapPlan($fallbackController)['blocks'],fn($block)=>$block['o:layout']==='mappingMap'),'unverified Mapping versions use the static fallback');
$manager->version='2.4.1'; $manager->codeVersion='2.4.0';
multimediaCheck(!array_filter(syntheticMapPlan($fallbackController)['blocks'],fn($block)=>$block['o:layout']==='mappingMap'),'mismatched installed and code versions use the static fallback');
$manager->installed=false;
multimediaCheck(!array_filter(syntheticMapPlan($fallbackController)['blocks'],fn($block)=>$block['o:layout']==='mappingMap'),'missing Mapping uses the static fallback');
$actionMapItem=new MultimediaItem(700);
$actionMapItem->setMedia([
    new MultimediaMedia(701,'https://example.omeka.net/files/original/map-first.jpg',$actionMapItem,'image/jpeg'),
    new MultimediaMedia(702,'https://example.omeka.net/files/original/map-second.jpg',$actionMapItem,'image/jpeg'),
]);
$actionMapApi=new BatchActionApi($actionMapItem);
$actionMapManager=new MapFixtureManager();
$actionMap=new BatchActionController(new MultimediaDatabase(),$actionMapApi,null,null,$actionMapManager);
$actionMap->recordsByItem=$mapController->recordsByItem;
$actionMap->pages['/exhibits/show/synthetic/map']=$mapController->html;
$actionMap->input=new BatchActionParams();
$actionMap->input->query=['source'=>'https://example.omeka.net','page'=>'/exhibits/show/synthetic/map','mode'=>'preview'];
$mapReview=$actionMap->indexAction()->data;
multimediaCheck(!$mapReview['error'] && $mapReview['plan'] && $mapReview['plan']['requires_embed_review'],'native map preflight is available for explicit review');
$actionMap->isPost=true;
$actionMap->input->query['mode']='create';
$actionMap->input->post=['site_id'=>1,'token'=>$mapReview['token'],'confirm'=>'yes','review_embeds'=>'yes','fingerprint'=>$mapReview['plan']['fingerprint']];
$actionMapManager->state='not_active';
$changedMap=$actionMap->indexAction()->data;
multimediaCheck(str_contains($changedMap['error'],'Source or mapping changed') && !$actionMapApi->created,'a Mapping state change blocks creation until a new review');
$actionMapManager->state='active';
$actionMapItem->setMedia([
    new MultimediaMedia(799,'https://example.omeka.net/files/original/map-first.jpg',$actionMapItem,'image/jpeg'),
    new MultimediaMedia(702,'https://example.omeka.net/files/original/map-second.jpg',$actionMapItem,'image/jpeg'),
]);
$changedMapMedia=$actionMap->indexAction()->data;
multimediaCheck(str_contains($changedMapMedia['error'],'Source or mapping changed') && !$actionMapApi->created,'a changed verified map photograph blocks creation until a new review');
$actionMapItem->setMedia([
    new MultimediaMedia(701,'https://example.omeka.net/files/original/map-first.jpg',$actionMapItem,'image/jpeg'),
    new MultimediaMedia(702,'https://example.omeka.net/files/original/map-second.jpg',$actionMapItem,'image/jpeg'),
]);
$actionMap->rateLimited=true;
$rateLimitedMap=$actionMap->indexAction()->data;
multimediaCheck(str_contains($rateLimitedMap['error'],'HTTP 429') && !$actionMapApi->created,'map creation revalidation stops on HTTP 429');
$actionMap->rateLimited=false;
$createdMap=$actionMap->indexAction()->data;
multimediaCheck(!$createdMap['error'] && count($actionMapApi->created)===1 && count(array_filter($actionMapApi->created[0]['o:block'],fn($block)=>$block['o:layout']==='mappingMap'))===1,'reviewed map creation writes native page blocks without changing shared items');
function syntheticMapPlan($controller) {
    $preview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($controller,'example.omeka.net','/exhibits/show/synthetic/page','https://example.omeka.net');
    return (new ReflectionMethod(IndexController::class,'plan'))->invoke($controller,$preview);
}
[$missingFixture]=syntheticMapGallery(7,4);
$missingFixture->recordsByItem[1001]=[];
multimediaFailure(fn()=>syntheticMapPlan($missingFixture),'missing','a map marker with no exact Classic file is blocked');
[$ambiguousFixture]=syntheticMapGallery(7,4);
$duplicate=$ambiguousFixture->recordsByItem[1001][0]; $duplicate['id']=9999;
$ambiguousFixture->recordsByItem[1001][]=$duplicate;
multimediaFailure(fn()=>syntheticMapPlan($ambiguousFixture),'ambiguous','multiple Classic thumbnail matches are blocked');
[$badOwnerFixture]=syntheticMapGallery(7,4);
$badOwnerFixture->recordsByItem[1001][0]['item']['id']=9999;
multimediaFailure(fn()=>syntheticMapPlan($badOwnerFixture),'missing','Classic file ownership must match the source item');
[$badMimeFixture]=syntheticMapGallery(7,4);
$badMimeFixture->recordsByItem[1001][0]['mime_type']='application/pdf';
multimediaFailure(fn()=>syntheticMapPlan($badMimeFixture),'missing','non-image map media is blocked');
[$unavailableFixture]=syntheticMapGallery(7,4); $unavailableFixture->apiFailure=true;
multimediaFailure(fn()=>syntheticMapPlan($unavailableFixture),'missing','unavailable Classic metadata cannot use a map media fallback');
[$filenameFixture,,$filenameApi]=syntheticMapGallery(7,4);
$filenameItem=$filenameApi->items[5001];
$filenameItem->setMedia([new MultimediaMedia(8001,'synthetic-1001.jpg',$filenameItem,'image/jpeg')]);
multimediaFailure(fn()=>syntheticMapPlan($filenameFixture),'missing','a filename alone cannot identify a local map image');
[$duplicateLocalFixture,,$duplicateLocalApi]=syntheticMapGallery(7,4);
$duplicateItem=$duplicateLocalApi->items[5001];
$duplicateItem->setMedia([
    new MultimediaMedia(8001,'https://example.omeka.net/files/original/synthetic-1001.jpg',$duplicateItem,'image/jpeg'),
    new MultimediaMedia(8999,'https://example.omeka.net/files/original/synthetic-1001.jpg',$duplicateItem,'image/jpeg'),
]);
multimediaFailure(fn()=>syntheticMapPlan($duplicateLocalFixture),'ambiguous','duplicate local map image sources are blocked');
[$duplicateOriginalFixture]=syntheticMapGallery(7,4);
$duplicateOriginal=$duplicateOriginalFixture->recordsByItem[1001][0];
$duplicateOriginal['id']=9999;
$duplicateOriginal['file_urls']['thumbnail']='https://example.omeka.net/files/square_thumbnails/other.jpg';
$duplicateOriginalFixture->recordsByItem[1001][]=$duplicateOriginal;
multimediaFailure(fn()=>syntheticMapPlan($duplicateOriginalFixture),'ambiguous','a local original URL shared by multiple Classic files is blocked');
[$missingThumbnailFixture,,$missingThumbnailApi]=syntheticMapGallery(7,4);
$missingThumbnailItem=$missingThumbnailApi->items[5001];
$missingThumbnailItem->setMedia([new MissingThumbMedia(8001,'https://example.omeka.net/files/original/synthetic-1001.jpg',$missingThumbnailItem,'image/jpeg')]);
multimediaFailure(fn()=>syntheticMapPlan($missingThumbnailFixture),'missing','map images without local thumbnails are blocked');
[$wrongLocalOwnerFixture,,$wrongLocalOwnerApi]=syntheticMapGallery(7,4);
$wrongLocalOwnerApi->items[5001]->setMedia([new MultimediaMedia(8001,'https://example.omeka.net/files/original/synthetic-1001.jpg',new MultimediaItem(9999),'image/jpeg')]);
try { syntheticMapPlan($wrongLocalOwnerFixture); throw new RuntimeException('FAIL: wrong local map media owner was accepted'); }
catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'ownership'),'map media must belong to its mapped local item'); }
[$limitedMap]=syntheticMapGallery(7,4); $limitedMap->rateLimited=true;
try { syntheticMapPlan($limitedMap); throw new RuntimeException('FAIL: map HTTP 429 was ignored'); }
catch (\ExpressExhibitImporter\Controller\SourceRateLimitException $e) { multimediaCheck(count($limitedMap->queries)===1,'map HTTP 429 stops further API requests'); }
[$budgetMap]=syntheticMapGallery(7,4);
(new ReflectionProperty(IndexController::class,'fileApiRequests'))->setValue($budgetMap,128);
try { syntheticMapPlan($budgetMap); throw new RuntimeException('FAIL: map request budget was ignored'); }
catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'request limit') && $budgetMap->queries===[],'map request exhaustion blocks before another source request'); }
[$markerBudgetMap]=syntheticMapGallery(7,4);
(new ReflectionProperty(IndexController::class,'mapMarkersProcessed'))->setValue($markerBudgetMap,99);
try { syntheticMapPlan($markerBudgetMap); throw new RuntimeException('FAIL: map marker budget was ignored'); }
catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'marker limit') && $markerBudgetMap->queries===[],'map marker exhaustion blocks before a file request'); }
[$previewBudgetMap]=syntheticMapGallery(7,4);
preg_match('~<div class="exhibit-block layout-geolocation-map">.*?</script>\s*<div class="geolocation-map"></div>\s*</div>~s',$previewBudgetMap->html,$mapFragment);
multimediaCheck(isset($mapFragment[0]),'synthetic map block can be repeated for the preview budget');
$previewBudgetMap->html=str_replace('<div class="exhibit-block layout-gallery">',str_repeat($mapFragment[0],14).'<div class="exhibit-block layout-gallery">',$previewBudgetMap->html);
$budgetPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($previewBudgetMap,'example.omeka.net','/exhibits/show/synthetic/page','https://example.omeka.net');
multimediaCheck(str_contains($budgetPreview['blocks'][14]['map_error'],'marker limit') && $previewBudgetMap->queries===[],'preview blocks more than 100 markers across map blocks before requesting files');
[$deadlineMap]=syntheticMapGallery(7,4);
(new ReflectionProperty(IndexController::class,'mapDeadline'))->setValue($deadlineMap,microtime(true)-1);
try { syntheticMapPlan($deadlineMap); throw new RuntimeException('FAIL: map deadline was ignored'); }
catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'time limit') && $deadlineMap->queries===[],'map deadline blocks before a file request'); }
[$markupController,$markupLocations]=syntheticMapGallery(7,4);
$parseMarker=new ReflectionMethod(IndexController::class,'parseMapMarkerHtml');
foreach ([
    str_replace('alt="Photo 1"','alt="Photo 1" onerror="evil()"',$markupLocations[0]['html']),
    str_replace('<p>Marker caption 1</p>','<p><script>evil()</script></p>',$markupLocations[0]['html']),
] as $unsafeMarker) {
    try { $parseMarker->invoke($markupController,$unsafeMarker,'example.omeka.net'); throw new RuntimeException('FAIL: unsafe marker was accepted'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'unsupported'),'unsafe marker markup or attributes are blocked'); }
}
$badMapController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$badMapController->html=str_replace('"lat":41.2131788','"lat":91',$mapController->html);
$badMapPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($badMapController,'example.omeka.net','/exhibits/show/archivedevelopment/resources-for-research','https://example.omeka.net');
try {
    (new ReflectionMethod(IndexController::class,'plan'))->invoke($badMapController,$badMapPreview);
    throw new RuntimeException('FAIL: out-of-range map coordinates were accepted');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'Interactive map data could not be validated') && str_contains($e->getMessage(),'invalid coordinates'),'out-of-range map coordinates block fallback with a specific diagnostic');
}
$duplicateMapKeyController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$duplicateMapKeyController->html=str_replace('"lat":41.2131788','"lat":41.2131788,"lat":41.2131788',$mapController->html);
$duplicateMapKeyPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($duplicateMapKeyController,'example.omeka.net','/exhibits/show/archivedevelopment/resources-for-research','https://example.omeka.net');
try {
    (new ReflectionMethod(IndexController::class,'plan'))->invoke($duplicateMapKeyController,$duplicateMapKeyPreview);
    throw new RuntimeException('FAIL: duplicate map JSON keys were accepted');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'duplicate object keys'),'ambiguous duplicate map JSON keys block conversion');
}
$mismatchedMarkerController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$mismatchedMarkerController->html=str_replace('\/item\/119\\" class=\\"exhibit-item-link\\"><img','\/item\/120\\" class=\\"exhibit-item-link\\"><img',$mapController->html);
$mismatchedMarkerPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($mismatchedMarkerController,'example.omeka.net','/exhibits/show/archivedevelopment/resources-for-research','https://example.omeka.net');
try {
    (new ReflectionMethod(IndexController::class,'plan'))->invoke($mismatchedMarkerController,$mismatchedMarkerPreview);
    throw new RuntimeException('FAIL: mismatched map marker links were accepted');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'title and thumbnail links refer to different items'),'map markers require title and thumbnail links to resolve to the same original item');
}
$missingMapDatabase=new MultimediaDatabase();
$missingMapDatabase->itemMappings=[];
$missingMapController=new MultimediaController($missingMapDatabase,new MultimediaApi(new MultimediaItem(700)));
$missingMapController->html=$mapController->html;
$missingMapPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($missingMapController,'example.omeka.net','/exhibits/show/archivedevelopment/resources-for-research','https://example.omeka.net');
try {
    (new ReflectionMethod(IndexController::class,'plan'))->invoke($missingMapController,$missingMapPreview);
    throw new RuntimeException('FAIL: unmapped map items were accepted');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'Map marker original item 118 has missing source-specific item mapping'),'map fallback requires a unique source-specific item mapping');
}
$ambiguousMapDatabase=new MultimediaDatabase();
$ambiguousMapDatabase->itemMappings=[['item_id'=>700],['item_id'=>702]];
$ambiguousMapController=new MultimediaController($ambiguousMapDatabase,new MultimediaApi(new MultimediaItem(700)));
$ambiguousMapController->html=$mapController->html;
$ambiguousMapPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($ambiguousMapController,'example.omeka.net','/exhibits/show/archivedevelopment/resources-for-research','https://example.omeka.net');
try {
    (new ReflectionMethod(IndexController::class,'plan'))->invoke($ambiguousMapController,$ambiguousMapPreview);
    throw new RuntimeException('FAIL: ambiguous map item mapping was accepted');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'Map marker original item 118 has ambiguous source-specific item mapping'),'ambiguous map source mappings block location-list conversion');
}
$misownedMapController=new MultimediaController(new MultimediaDatabase(),new MismatchedMapApi());
$misownedMapController->html=$mapController->html;
$misownedMapPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($misownedMapController,'example.omeka.net','/exhibits/show/archivedevelopment/resources-for-research','https://example.omeka.net');
try {
    (new ReflectionMethod(IndexController::class,'plan'))->invoke($misownedMapController,$misownedMapPreview);
    throw new RuntimeException('FAIL: mismatched local map item was accepted');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'mapping ownership could not be verified'),'map fallback rejects a local API item that differs from its Classic Importer mapping');
}

[$wrongMimeController]=multimediaController([[1901,'https://example.omeka.net/files/original/synthetic-document.pdf','application/pdf']],[pdfRecord('image/jpeg')]);
multimediaFailure(fn()=>multimediaPlan($wrongMimeController),'missing','non-PDF Classic MIME type blocks PDF matching');
[$wrongLocalController]=multimediaController([[1901,'https://example.omeka.net/files/original/synthetic-document.pdf','image/jpeg']],[$record]);
multimediaFailure(fn()=>multimediaPlan($wrongLocalController),'missing','non-PDF local Omeka media cannot satisfy a PDF attachment');
[$missingController]=multimediaController([[1901,'https://example.omeka.net/files/original/other.pdf','application/pdf']],[]);
multimediaFailure(fn()=>multimediaPlan($missingController),'missing','unresolved PDF attachment is blocked rather than guessed');
[$wrongOwnerController]=multimediaController([[1901,'https://example.omeka.net/files/original/synthetic-document.pdf','application/pdf']],[pdfRecord('application/pdf','synthetic-document.pdf','https://example.omeka.net/files/original/synthetic-document.pdf',99)]);
multimediaFailure(fn()=>multimediaPlan($wrongOwnerController),'missing','incorrect Classic file item ownership blocks PDF matching');
[$ambiguousController]=multimediaController([
    [1901,'https://example.omeka.net/files/original/synthetic-document.pdf','application/pdf'],
    [1902,'https://example.omeka.net/files/original/synthetic-document.pdf','application/pdf'],
],[$record]);
multimediaFailure(fn()=>multimediaPlan($ambiguousController),'ambiguous','ambiguous existing PDF media is blocked');
$wrongOwnerItem=new MultimediaItem(999);
$ownerMismatch=new MultimediaMedia(1901,'https://example.omeka.net/files/original/synthetic-document.pdf',$wrongOwnerItem,'application/pdf');
$mappedItem=new MultimediaItem(700); $mappedItem->setMedia([$ownerMismatch]);
$ownerController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi($mappedItem)); $ownerController->records=[$record];
$ownerBlocked=false;
try { multimediaPlan($ownerController); }
catch (RuntimeException $e) { $ownerBlocked=str_contains($e->getMessage(),'ownership'); }
multimediaCheck($ownerBlocked,'media ownership mismatch blocks PDF resolution');

$standaloneController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$standaloneController->html='<h1>Standalone PDF</h1><div id="exhibit-blocks"><div class="exhibit-block layout-text"><p>Narrative.</p></div><iframe title="Standalone PDF" src="'.$pdfViewer.'"></iframe></div>';
$standalonePreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($standaloneController,'example.omeka.net','/exhibits/show/synthetic/standalone','https://example.omeka.net');
multimediaCheck(count($standalonePreview['standalone_attachments'])===1,'standalone PdfEmbed viewer is reported rather than silently discarded');
try {
    (new ReflectionMethod(IndexController::class,'plan'))->invoke($standaloneController,$standalonePreview);
    throw new RuntimeException('FAIL: standalone PDF import was not blocked');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'outside a recognized content block'),'standalone PDF without safe item/caption association blocks import');
}

$unsupportedController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$unsupportedController->html='<h1>Unsupported media</h1><div id="exhibit-blocks"><div class="exhibit-block layout-text"><p>Narrative remains in source.</p><video controls><source src="https://media.example.invalid/synthetic.mp4" type="video/mp4"></video></div></div>';
$unsupportedPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($unsupportedController,'example.omeka.net','/exhibits/show/synthetic/unsupported','https://example.omeka.net');
multimediaCheck($unsupportedPreview['blocks'][0]['unsupported_media'][0]['type']==='video','unsupported HTML5 media is classified in preflight');
try {
    (new ReflectionMethod(IndexController::class,'plan'))->invoke($unsupportedController,$unsupportedPreview);
    throw new RuntimeException('FAIL: unsupported media import was not blocked');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'Unsupported VIDEO attachment'),'unsupported multimedia loss is reported and blocks creation');
}

[$objectController,$objectDb,$objectApi]=objectFixtureController();
[$objectPreview,$objectPlan]=multimediaPlan($objectController);
multimediaCheck($objectPreview['blocks'][0]['attachments'][0]['id']===null && $objectPreview['blocks'][0]['attachments'][0]['type']==='pdf','object PDF is extracted without inferring an item from the gallery');
multimediaCheck(array_column($objectPlan['media_resolutions'],'remote_item_id')===[42,110,109,108] && array_column($objectPlan['media_resolutions'],'media_id')===[1903,2110,2109,2108],'object PDF and three gallery images resolve to their own verified items and media in order');
multimediaCheck(array_column($objectPlan['blocks'],'o:layout')===['pageTitle','media','html','media'],'PDF, narrative, and subsequent gallery retain their source order');
multimediaCheck($objectPlan['blocks'][1]['o:attachment'][0]['o:caption']==='<p>Synthetic album caption.</p>' && array_column($objectPlan['blocks'][3]['o:attachment'],'o:caption')===['First image caption.','Second image caption.','Third image caption.'],'PDF and gallery captions remain associated with their respective media');
$objectHtml=$objectPlan['blocks'][2]['o:data']['html'];
multimediaCheck(strpos($objectHtml,'First narrative paragraph.')<strpos($objectHtml,'Second narrative paragraph.') && !preg_match('~<object|<iframe|album\.pdf|SIGNATURE_VALUE~i',$objectHtml),'narrative paragraphs remain ordered without object HTML or signed URLs');
multimediaCheck(!str_contains(json_encode($objectPreview),'SIGNATURE_VALUE') && !str_contains(json_encode($objectPlan),'SIGNATURE_VALUE'),'object signing parameters are absent from preview and planned output');
multimediaCheck($objectController->queries===['/api/files?item=42&page=1&per_page=50','/api/files?item=110&page=1&per_page=50','/api/files?item=109&page=1&per_page=50','/api/files?item=108&page=1&per_page=50'],'only source Files API metadata is queried, never the object URL');
$mappingQueries=array_values(array_filter($objectDb->queries,fn($query)=>str_contains($query[0],'r.item_id = ?')));
multimediaCheck(count($mappingQueries)===1 && $mappingQueries[0][1]===[700,'https://example.omeka.net/api','https://example.omeka.net/api/','item'],'object PDF parent mapping is scoped to its exact local item and source endpoint');

$checksumRoot=tempnam(sys_get_temp_dir(),'eei-pdf-');
if ($checksumRoot===false || !unlink($checksumRoot) || !mkdir($checksumRoot) || !mkdir($checksumRoot.'/original')) throw new RuntimeException('Cannot create isolated PDF checksum test directory.');
$checksumBytes="%PDF-1.4\nSynthetic checksum fixture.\n%%EOF\n";
$checksumPath=$checksumRoot.'/original/synthetic.pdf';
if (file_put_contents($checksumPath,$checksumBytes)!==strlen($checksumBytes)) throw new RuntimeException('Cannot create isolated PDF checksum fixture.');
try {
    $iframeCases=[
        ['nw-prevention-pdf.html','framework of analysis for atrocity crimes_en.pdf',88,95,4269,'8e1b57c98881b8216a247a77b3bc4e16'],
        ['nw-tolowa-pdf.html',"Tolowa Dee-ni' Nation | Offical website of the Tolowa Dee-ni Nation.pdf",92,98,4271,'b1b57e7f57a8594600313f6b8b293679'],
    ];
    foreach ($iframeCases as $case) {
        [$iframe,$iframeDb]=iframeFilenameFixture($checksumRoot,$checksumBytes,...$case);
        multimediaCheck(count($iframeDb->localPdfCandidates)===12 && $iframeDb->localPdfCandidates[11]['media_id']===$case[4],$case[0].' target follows eleven mapped PDFs');
        [$iframePreview,$iframePlan]=multimediaPlan($iframe);
        $attachment=$iframePreview['blocks'][0]['attachments'][0];
        multimediaCheck($attachment['id']===null && $attachment['fallback_filename']===$case[1],$case[0].' parser supplies the archival title without an item link');
        multimediaCheck($iframePlan['media_resolutions'][0]['remote_item_id']===$case[2] && $iframePlan['media_resolutions'][0]['media_id']===$case[4],$case[0].' preflight resolves the exact source-owned PDF beyond the initial nine');
        multimediaCheck(str_contains($iframePlan['media_resolutions'][0]['method'],'MD5') && str_contains($iframePlan['media_resolutions'][0]['method'],'SHA-256'),$case[0].' verifies the Classic and local checksums');
        multimediaCheck(!str_contains(json_encode($iframePlan),'SYNTHETIC'),$case[0].' does not expose signed URL credentials');

        [$invalidTitle]=iframeFilenameFixture($checksumRoot,$checksumBytes,...$case);
        $invalidTitle->html=str_replace($case[1],'../unsafe.pdf',$invalidTitle->html);
        $invalidPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($invalidTitle,'example.omeka.net','/exhibits/show/synthetic/multimedia','https://example.omeka.net');
        multimediaCheck(!isset($invalidPreview['blocks'][0]['attachments'][0]['fallback_filename']),$case[0].' rejects unsafe filename titles');

        [$noHint]=iframeFilenameFixture($checksumRoot,$checksumBytes,...$case);
        $noHint->simulatePdfRequestBudget=true;
        $noHint->html=str_replace($case[1],'Additional Information',$noHint->html);
        try {
            multimediaPlan($noHint);
            throw new RuntimeException('FAIL: missing filename hint unexpectedly resolved.');
        } catch (RuntimeException $e) {
            multimediaCheck(str_contains($e->getMessage(),'source request budget') && count($noHint->queries)===8,$case[0].' target is excluded without the title hint');
        }
        [$misleading]=iframeFilenameFixture($checksumRoot,$checksumBytes,...$case);
        $misleading->html=str_replace($case[1],'unrelated-0.pdf',$misleading->html);
        multimediaFailure(fn()=>multimediaPlan($misleading),'missing',$case[0].' misleading title cannot select an unrelated same-checksum PDF');

        [$wrongIdentity]=iframeFilenameFixture($checksumRoot,$checksumBytes,...$case);
        $wrongIdentity->recordsByItem[$case[2]][0]['file_urls']['original']='https://d1y502jg6fpugt.cloudfront.net/27281/archive/files/different.pdf';
        multimediaFailure(fn()=>multimediaPlan($wrongIdentity),'missing',$case[0].' matching filename and checksum cannot replace URL identity');
        [$conflictingIdentity]=iframeFilenameFixture($checksumRoot,$checksumBytes,...$case);
        $conflictingIdentity->recordsByItem[$case[2]][0]['file_urls']['original']=[$conflictingIdentity->recordsByItem[$case[2]][0]['file_urls']['original'],'https://d1y502jg6fpugt.cloudfront.net/27281/archive/files/different.pdf'];
        multimediaFailure(fn()=>multimediaPlan($conflictingIdentity),'ambiguous',$case[0].' contradictory Classic URL identities block selection');
        foreach (['mime_type'=>'image/jpeg','size'=>strlen($checksumBytes)+1,'authentication'=>str_repeat('0',32)] as $field=>$badValue) {
            [$badMetadata]=iframeFilenameFixture($checksumRoot,$checksumBytes,...$case);
            $badMetadata->recordsByItem[$case[2]][0][$field]=$badValue;
            try {
                multimediaPlan($badMetadata);
                throw new RuntimeException('FAIL: invalid '.$field.' unexpectedly resolved.');
            } catch (RuntimeException $e) {
                multimediaCheck(!str_starts_with($e->getMessage(),'FAIL:'),$case[0].' rejects invalid '.$field);
            }
            [$badLocalSha,,,$badLocalMedia]=iframeFilenameFixture($checksumRoot,$checksumBytes,...$case);
            $badLocalMedia->hash=str_repeat('0',64);
            try {
                multimediaPlan($badLocalSha);
                throw new RuntimeException('FAIL: invalid local checksum unexpectedly resolved.');
            } catch (RuntimeException $e) {
                multimediaCheck(!str_starts_with($e->getMessage(),'FAIL:'),$case[0].' rejects invalid local SHA-256');
            }
            [$badRemoteOwner]=iframeFilenameFixture($checksumRoot,$checksumBytes,...$case);
            $badRemoteOwner->recordsByItem[$case[2]][0]['item']['id']=$case[2]+1;
            try {
                multimediaPlan($badRemoteOwner);
                throw new RuntimeException('FAIL: invalid Classic parent unexpectedly resolved.');
            } catch (RuntimeException $e) {
                multimediaCheck(str_contains($e->getMessage(),'invalid parent item'),$case[0].' rejects an incorrect Classic parent');
            }
        }
        [$badOwner,$badOwnerDb]=iframeFilenameFixture($checksumRoot,$checksumBytes,...$case);
        $badOwnerDb->candidateOwners[$case[2]]=[['item_id'=>701]];
        try {
            multimediaPlan($badOwner);
            throw new RuntimeException('FAIL: incorrect source-specific ownership unexpectedly resolved.');
        } catch (RuntimeException $e) {
            multimediaCheck(str_contains($e->getMessage(),'candidate limit') || str_contains($e->getMessage(),'Missing PDF media'),$case[0].' rejects incorrect source-specific ownership');
        }
    }

    [$scanBudget,$scanDb]=iframeFilenameFixture($checksumRoot,$checksumBytes,...$iframeCases[0]);
    $scanBudget->simulatePdfRequestBudget=true;
    for ($index=0;$index<9;$index++) {
        $scanDb->localPdfCandidates[$index]['source']=$iframeCases[0][1];
    }
    try {
        multimediaPlan($scanBudget);
        throw new RuntimeException('FAIL: broad candidate scan exceeded its request budget.');
    } catch (RuntimeException $e) {
        multimediaCheck(str_contains($e->getMessage(),'source request budget') && count($scanBudget->queries)===8,'broad candidate scan is stopped before its ninth Classic API request');
        multimediaCheck(!(new ReflectionProperty(IndexController::class,'pdfFallbackActive'))->getValue($scanBudget),'PDF request budget state is restored after scan failure');
    }

    $fingerprints=[];
    foreach (["LF"=>"\n","CRLF"=>"\r\n"] as $lineName=>$ending) {
        [$checksumController]=checksumFixtureController($checksumRoot,$checksumBytes);
        $checksumController->html=str_replace("\n",$ending,str_replace(["\r\n","\r"],"\n",$checksumController->html));
        [$checksumPreview,$checksumPlan]=multimediaPlan($checksumController);
        multimediaCheck(array_column($checksumPlan['media_resolutions'],'remote_item_id')===[42,110,109,108] && array_column($checksumPlan['media_resolutions'],'media_id')===[1903,2110,2109,2108],$lineName.' filename-backed object resolves through verified Classic and local checksums');
        multimediaCheck(str_contains($checksumPlan['media_resolutions'][0]['method'],'legacy MD5') && $checksumPlan['blocks'][1]['o:attachment'][0]['o:caption']==='<p>Synthetic album caption.</p>' && array_column($checksumPlan['blocks'],'o:layout')===['pageTitle','media','html','media'],$lineName.' fallback retains caption, narrative and gallery order');
        multimediaCheck(!str_contains(json_encode($checksumPreview),'SIGNATURE_VALUE'),$lineName.' checksum preview excludes signing credentials');
        $fingerprints[$lineName]=$checksumPlan['fingerprint'];
    }
    [$checksumRotated]=checksumFixtureController($checksumRoot,$checksumBytes);
    $checksumRotated->html=str_replace('SIGNATURE_VALUE','ROTATED_SIGNATURE',$checksumRotated->html);
    [, $rotatedChecksumPlan]=multimediaPlan($checksumRotated);
    $currentEnding=str_contains($checksumRotated->html,"\r\n")?'CRLF':'LF';
    multimediaCheck($rotatedChecksumPlan['fingerprint']===$fingerprints[$currentEnding],'rotating object signatures do not change checksum plan fingerprint');
    [$checksumBatch]=checksumFixtureController($checksumRoot,$checksumBytes);
    $checksumBatch->pages=[
        '/exhibits/show/synthetic'=>'<h1>Synthetic exhibit</h1><div id="content"><p>Introduction.</p><a href="/exhibits/show/synthetic/album">Album</a></div>',
        '/exhibits/show/synthetic/album'=>$checksumBatch->html,
    ];
    $checksumBatchMethod=new ReflectionMethod(IndexController::class,'batchPlan');
    $reviewedChecksumBatch=$checksumBatchMethod->invoke($checksumBatch,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
    multimediaCheck(!$reviewedChecksumBatch['blocked'],'checksum-backed batch preflight is reviewable');
    $changedBytes=str_replace('fixture','changed',$checksumBytes);
    if (file_put_contents($checksumPath,$changedBytes)!==strlen($changedBytes)) throw new RuntimeException('Cannot update isolated PDF checksum fixture.');
    [$changedChecksum]=checksumFixtureController($checksumRoot,$changedBytes);
    [, $changedChecksumPlan]=multimediaPlan($changedChecksum);
    multimediaCheck($changedChecksumPlan['fingerprint']!==$fingerprints[$currentEnding],'changed verified file bytes change the preflight fingerprint');
    [$changedChecksumBatch]=checksumFixtureController($checksumRoot,$changedBytes);
    $changedChecksumBatch->pages=$checksumBatch->pages;
    $revalidatedChecksumBatch=$checksumBatchMethod->invoke($changedChecksumBatch,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
    try {
        (new ReflectionMethod(IndexController::class,'assertBatchReady'))->invoke(null,$revalidatedChecksumBatch,$reviewedChecksumBatch['fingerprint']);
        throw new RuntimeException('Expected changed checksum evidence to block creation');
    } catch (RuntimeException $e) {
        multimediaCheck(str_contains($e->getMessage(),'Preflight changed'),'creation revalidation rejects changed checksum evidence');
    }
    if (file_put_contents($checksumPath,$checksumBytes)!==strlen($checksumBytes)) throw new RuntimeException('Cannot restore isolated PDF checksum fixture.');
    [$duplicateCandidate,$duplicateDb]=checksumFixtureController($checksumRoot,$checksumBytes);
    $duplicateDb->filenameCandidates[]=['media_id'=>1904,'item_id'=>700,'source'=>'Synthetic album.pdf','media_type'=>'application/pdf'];
    try { multimediaPlan($duplicateCandidate); throw new RuntimeException('Expected duplicate local filenames to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'duplicate local filenames'),'duplicate local filenames are blocked'); }
    [$duplicateVerified,$duplicateVerifiedDb,$duplicateVerifiedApi]=checksumFixtureController($checksumRoot,$checksumBytes);
    $duplicateVerifiedDb->filenameCandidates[]=['media_id'=>1904,'item_id'=>701,'source'=>'Synthetic album.pdf','media_type'=>'application/pdf'];
    $duplicateVerifiedDb->candidateMappings[701]=[['remote_id'=>43]];
    $duplicateVerifiedDb->candidateOwners[43]=[['item_id'=>701]];
    $duplicateItem=new MultimediaItem(701);
    $duplicateMedia=new ChecksumFixtureMedia(1904,'Synthetic album.pdf',$duplicateItem,'application/pdf');
    $duplicateMedia->fileName='synthetic.pdf'; $duplicateMedia->hash=hash('sha256',$checksumBytes); $duplicateMedia->length=strlen($checksumBytes);
    $duplicateItem->setMedia([$duplicateMedia]); $duplicateVerifiedApi->items[701]=$duplicateItem;
    $duplicateVerified->recordsByItem[43]=[array_merge($duplicateVerified->recordsByItem[42][0],['id'=>902,'item'=>['id'=>43]])];
    multimediaFailure(fn()=>multimediaPlan($duplicateVerified),'ambiguous','multiple checksum-verified candidates are blocked across mapped items');

    $targetUrl='https://storage.example.invalid/archive/files/Whilkut-record.pdf';
    [$manyUnrelated,$manyUnrelatedDb,$manyUnrelatedApi]=checksumFixtureController($checksumRoot,$checksumBytes);
    $manyUnrelatedDb->filenameCandidates=[];
    $manyUnrelatedDb->localPdfCandidates=[];
    for ($index=0;$index<10;$index++) {
        $otherItemId=800+$index;
        $otherMediaId=1800+$index;
        $otherItem=new MultimediaItem($otherItemId);
        $otherMedia=new ChecksumFixtureMedia($otherMediaId,'unrelated-'.$index.'.pdf',$otherItem,'application/pdf');
        $otherMedia->fileName='synthetic.pdf'; $otherMedia->hash=hash('sha256',$checksumBytes); $otherMedia->length=strlen($checksumBytes);
        $otherItem->setMedia([$otherMedia]); $manyUnrelatedApi->items[$otherItemId]=$otherItem;
        $manyUnrelatedDb->candidateMappings[$otherItemId]=[['remote_id'=>8000+$index]];
        $manyUnrelatedDb->candidateOwners[8000+$index]=[['item_id'=>$otherItemId]];
        $manyUnrelatedDb->localPdfCandidates[]=['media_id'=>$otherMediaId,'item_id'=>$otherItemId,'source'=>'unrelated-'.$index.'.pdf','media_type'=>'application/pdf'];
    }
    $targetItem=$manyUnrelatedApi->items[700];
    $targetMedia=new ChecksumFixtureMedia(1903,'Whilkut-record.pdf',$targetItem,'application/pdf');
    $targetMedia->fileName='synthetic.pdf'; $targetMedia->hash=hash('sha256',$checksumBytes); $targetMedia->length=strlen($checksumBytes);
    $targetItem->setMedia([$targetMedia]);
    $manyUnrelatedDb->localPdfCandidates[]=['media_id'=>1903,'item_id'=>700,'source'=>'Whilkut-record.pdf','media_type'=>'application/pdf'];
    $manyUnrelatedDb->candidateMappings[700]=[['remote_id'=>42]];
    $manyUnrelatedDb->candidateOwners[42]=[['item_id'=>700]];
    $manyUnrelated->recordsByItem[42]=[array_merge(pdfRecord('application/pdf','Whilkut-record.pdf',$targetUrl,42,903),['stored'=>true,'size'=>strlen($checksumBytes),'authentication'=>hash('md5',$checksumBytes)])];
    $manyUnrelated->html=str_replace(
        ['Synthetic album.pdf','https://storage.example.invalid/archive/files/album.pdf'],
        ['Whilkut-record.pdf',$targetUrl],
        file_get_contents(__DIR__.'/fixtures/pdf-object-gallery.html')
    );
    try {
        [, $manyUnrelatedPlan]=multimediaPlan($manyUnrelated);
        multimediaCheck($manyUnrelatedPlan['media_resolutions'][0]['media_id']===1903,'unrelated local PDFs preceding a Whilkut-style target do not consume the narrowed candidate limit');
    } catch (RuntimeException $e) {
        throw new RuntimeException('FAIL: unrelated PDFs blocked a filename- and provenance-narrowed Whilkut-style candidate: '.$e->getMessage(),0,$e);
    }

    [$narrowedByFilename,$narrowedByFilenameDb]=checksumFixtureController($checksumRoot,$checksumBytes);
    $narrowedByFilenameDb->filenameCandidates=[];
    for ($index=0;$index<10;$index++) {
        $itemId=1000+$index; $mediaId=2000+$index; $remoteId=10000+$index;
        $narrowedByFilenameDb->filenameCandidates[]=['media_id'=>$mediaId,'item_id'=>$itemId,'source'=>'unrelated-'.$index.'.pdf','media_type'=>'application/pdf'];
        $narrowedByFilenameDb->candidateMappings[$itemId]=[['remote_id'=>$remoteId]];
        $narrowedByFilenameDb->candidateOwners[$remoteId]=[['item_id'=>$itemId]];
    }
    $narrowedByFilenameDb->filenameCandidates[]=['media_id'=>1903,'item_id'=>700,'source'=>'Synthetic album.pdf','media_type'=>'application/pdf'];
    $checksumByFilename=new ReflectionMethod(IndexController::class,'resolvePdfByChecksum');
    $checksumByFilenameResult=$checksumByFilename->invoke($narrowedByFilename,'example.omeka.net','https://storage.example.invalid/archive/files/album.pdf','https://example.omeka.net','Synthetic album.pdf');
    multimediaCheck($checksumByFilenameResult['media']->id()===1903,'the second checksum fallback narrows unrelated local PDFs by exact filename and source-specific provenance before applying its limit');

    [$exactMappedFilename,$exactMappedDb,$exactMappedApi,$exactMappedMedia]=checksumFixtureController($checksumRoot,$checksumBytes);
    $exactMappedFilenameValue='Tolowa_Deeni-Nation.pdf';
    $exactMappedUrl='https://d1234567890.cloudfront.net/27281/archive/files/98.pdf?X-Amz-Credential=SYNTHETIC&X-Amz-Signature=SYNTHETIC';
    $exactMappedFilename->recordsByItem[92]=[array_merge(
        pdfRecord('application/pdf',$exactMappedFilenameValue,$exactMappedUrl,92,98),
        ['stored'=>true,'size'=>strlen($checksumBytes),'authentication'=>hash('md5',$checksumBytes)]
    )];
    $exactMappedDb->candidateMappings[700]=[['remote_id'=>92]];
    $exactMappedDb->candidateOwners[92]=[['item_id'=>700]];
    $exactMappedDb->localPdfCandidates=[];
    for ($index=0;$index<12;$index++) {
        $exactMappedDb->localPdfCandidates[]=[
            'media_id'=>$index===11?1903:2200+$index,'item_id'=>700,
            'source'=>$index===11?$exactMappedFilenameValue:'unrelated-'.$index.'.pdf',
            'media_type'=>'application/pdf',
        ];
    }
    $exactMappedMedia=new ChecksumFixtureMedia(1903,$exactMappedFilenameValue,$exactMappedApi->items[700],'application/pdf');
    $exactMappedMedia->fileName='synthetic.pdf';
    $exactMappedMedia->hash=hash('sha256',$checksumBytes);
    $exactMappedMedia->length=strlen($checksumBytes);
    $exactMappedApi->items[700]->setMedia([$exactMappedMedia]);
    $exactMappedResult=(new ReflectionMethod(IndexController::class,'resolvePdfBySource'))->invoke(
        $exactMappedFilename,'example.omeka.net',$exactMappedUrl,'https://example.omeka.net',null,92,null
    );
    multimediaCheck(
        (int)$exactMappedResult['media']->id()===1903,
        'hash-named signed CDN PDF narrows twelve same-item local PDFs by exact mapped Classic filename before candidate-limit enforcement'
    );

    [$preventionFallback,$preventionDb,$preventionApi]=checksumFixtureController($checksumRoot,$checksumBytes);
    $preventionFilename='Prevention-document.pdf';
    $preventionUrl='https://storage.example.invalid/archive/files/prevention-record.pdf';
    $preventionItem=$preventionApi->items[700];
    $preventionMedia=new ChecksumFixtureMedia(1910,$preventionFilename,$preventionItem,'application/pdf');
    $preventionMedia->fileName='synthetic.pdf'; $preventionMedia->hash=hash('sha256',$checksumBytes); $preventionMedia->length=strlen($checksumBytes);
    $preventionItem->setMedia([$preventionMedia]);
    $preventionDb->filenameCandidates=[];
    for ($index=0;$index<10;$index++) {
        $preventionDb->filenameCandidates[]=['media_id'=>2100+$index,'item_id'=>1100+$index,'source'=>'unrelated-prevention-'.$index.'.pdf','media_type'=>'application/pdf'];
    }
    $preventionDb->filenameCandidates[]=['media_id'=>1910,'item_id'=>700,'source'=>$preventionFilename,'media_type'=>'application/pdf'];
    $preventionFallback->recordsByItem[42]=[array_merge(pdfRecord('application/pdf',$preventionFilename,$preventionUrl,42,910),['stored'=>true,'size'=>strlen($checksumBytes),'authentication'=>hash('md5',$checksumBytes)])];
    $preventionResult=$checksumByFilename->invoke($preventionFallback,'example.omeka.net',$preventionUrl,'https://example.omeka.net',$preventionFilename);
    multimediaCheck($preventionResult['media']->id()===1910,'a sanitized Prevention-style PDF resolves by exact embedded identity after unrelated same-source PDFs are excluded');

    [$duplicateOriginalName,$duplicateOriginalDb,$duplicateOriginalApi]=checksumFixtureController($checksumRoot,$checksumBytes);
    $duplicateOriginalName->recordsByItem[42][0]['file_urls']['original']=$targetUrl;
    $duplicateOriginalName->recordsByItem[42][0]['original_filename']='Synthetic album.pdf';
    $duplicateOriginalName->html=str_replace(
        'https://storage.example.invalid/archive/files/album.pdf',
        $targetUrl,
        file_get_contents(__DIR__.'/fixtures/pdf-object-gallery.html')
    );
    $duplicateOriginalDb->filenameCandidates[]=['media_id'=>1904,'item_id'=>701,'source'=>'Synthetic album.pdf','media_type'=>'application/pdf'];
    $duplicateOriginalDb->candidateMappings[701]=[['remote_id'=>43]];
    $duplicateOriginalDb->candidateOwners[43]=[['item_id'=>701]];
    $unrelatedSameNameItem=new MultimediaItem(701);
    $unrelatedSameNameMedia=new ChecksumFixtureMedia(1904,'Synthetic album.pdf',$unrelatedSameNameItem,'application/pdf');
    $unrelatedSameNameMedia->fileName='synthetic.pdf'; $unrelatedSameNameMedia->hash=hash('sha256',$checksumBytes); $unrelatedSameNameMedia->length=strlen($checksumBytes);
    $unrelatedSameNameItem->setMedia([$unrelatedSameNameMedia]);
    $duplicateOriginalApi->items[701]=$unrelatedSameNameItem;
    $duplicateOriginalName->recordsByItem[43]=[array_merge(pdfRecord('application/pdf','Synthetic album.pdf','https://storage.example.invalid/archive/files/other.pdf',43,904),['stored'=>true,'size'=>strlen($checksumBytes),'authentication'=>hash('md5',$checksumBytes)])];
    [$duplicateNamePreview,$duplicateNamePlan]=multimediaPlan($duplicateOriginalName);
    $duplicateNameMedia=array_values(array_filter($duplicateNamePlan['blocks'],fn($block)=>$block['o:layout']==='media'));
    multimediaCheck($duplicateNameMedia[0]['o:attachment'][0]['o:media']['o:id']===1903,'same-name PDFs with unrelated remote identities do not make a verified target ambiguous');

    [$duplicateRemote]=checksumFixtureController($checksumRoot,$checksumBytes);
    $duplicateRemote->recordsByItem[42][]=array_merge($duplicateRemote->recordsByItem[42][0],['id'=>902,'file_urls'=>['original'=>'https://storage.example.invalid/archive/files/other.pdf']]);
    try { multimediaPlan($duplicateRemote); throw new RuntimeException('Expected duplicate Classic filenames to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'ambiguous Classic filenames'),'duplicate remote filenames are blocked'); }
    [$wrongMapping,$wrongMappingDb]=checksumFixtureController($checksumRoot,$checksumBytes);
    $wrongMappingDb->candidateOwners[42]=[['item_id'=>701]];
    try { multimediaPlan($wrongMapping); throw new RuntimeException('Expected incorrect parent mapping to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'Missing PDF media'),'incorrect parent mapping is blocked'); }
    [$missingMapping,$missingMappingDb]=checksumFixtureController($checksumRoot,$checksumBytes);
    $missingMappingDb->candidateMappings[700]=[];
    try { multimediaPlan($missingMapping); throw new RuntimeException('Expected missing parent mapping to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'Missing PDF media'),'missing parent mapping is blocked'); }
    [$ambiguousMapping,$ambiguousMappingDb]=checksumFixtureController($checksumRoot,$checksumBytes);
    $ambiguousMappingDb->candidateMappings[700]=[['remote_id'=>42],['remote_id'=>43]];
    try { multimediaPlan($ambiguousMapping); throw new RuntimeException('Expected ambiguous parent mapping to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'Missing PDF media'),'ambiguous parent mapping is blocked'); }
    [$wrongRemoteOwner]=checksumFixtureController($checksumRoot,$checksumBytes);
    $wrongRemoteOwner->recordsByItem[42][0]['item']['id']=43;
    try { multimediaPlan($wrongRemoteOwner); throw new RuntimeException('Expected incorrect remote parent to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'invalid parent item'),'incorrect Classic parent ownership is blocked'); }
    [$badMd5]=checksumFixtureController($checksumRoot,$checksumBytes);
    $badMd5->recordsByItem[42][0]['authentication']=str_repeat('0',32);
    try { multimediaPlan($badMd5); throw new RuntimeException('Expected incorrect MD5 to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'checksum verification failed'),'incorrect Classic MD5 is blocked'); }
    [$badSha,,,$badShaMedia]=checksumFixtureController($checksumRoot,$checksumBytes);
    $badShaMedia->hash=str_repeat('0',64);
    try { multimediaPlan($badSha); throw new RuntimeException('Expected incorrect SHA-256 to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'checksum verification failed'),'incorrect local SHA-256 is blocked'); }
    [$badUrl]=checksumFixtureController($checksumRoot,$checksumBytes);
    $badUrl->recordsByItem[42][0]['file_urls']['original']='https://storage.example.invalid/archive/files/other.pdf';
    multimediaFailure(fn()=>multimediaPlan($badUrl),'missing','filename and checksum cannot substitute for an exact Classic original URL');
    [$badClassicMime]=checksumFixtureController($checksumRoot,$checksumBytes);
    $badClassicMime->recordsByItem[42][0]['mime_type']='image/jpeg';
    try { multimediaPlan($badClassicMime); throw new RuntimeException('Expected wrong Classic MIME to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'Classic metadata'),'wrong Classic MIME is blocked'); }
    [$missingDigest]=checksumFixtureController($checksumRoot,$checksumBytes);
    unset($missingDigest->recordsByItem[42][0]['authentication']);
    try { multimediaPlan($missingDigest); throw new RuntimeException('Expected missing checksum to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'Classic metadata'),'missing Classic checksum is blocked'); }
    [$wrongSize,,,$wrongSizeMedia]=checksumFixtureController($checksumRoot,$checksumBytes);
    $wrongSizeMedia->length++;
    try { multimediaPlan($wrongSize); throw new RuntimeException('Expected mismatched size to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'local ownership, MIME, size or SHA-256'),'mismatched local size is blocked'); }
    [$missingFile,,,$missingFileMedia]=checksumFixtureController($checksumRoot,$checksumBytes);
    $missingFileMedia->fileName='absent.pdf';
    try { multimediaPlan($missingFile); throw new RuntimeException('Expected missing PDF to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'file is missing'),'missing local original is blocked'); }
    [$unsupportedStore]=checksumFixtureController($checksumRoot,$checksumBytes);
    (new ReflectionProperty(IndexController::class,'fileStore'))->setValue($unsupportedStore,new stdClass());
    try { multimediaPlan($unsupportedStore); throw new RuntimeException('Expected unsupported store to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'requires the local Omeka file store'),'unsupported storage adapters are blocked'); }
    [$tooMany,$tooManyDb]=checksumFixtureController($checksumRoot,$checksumBytes);
    $tooManyDb->filenameCandidates=[];
    for ($index=0;$index<9;$index++) {
        $itemId=900+$index; $mediaId=1900+$index; $remoteId=9000+$index;
        $tooManyDb->filenameCandidates[]=['media_id'=>$mediaId,'item_id'=>$itemId,'source'=>'Synthetic album.pdf','media_type'=>'application/pdf'];
        $tooManyDb->candidateMappings[$itemId]=[['remote_id'=>$remoteId]];
        $tooManyDb->candidateOwners[$remoteId]=[['item_id'=>$itemId]];
    }
    try { multimediaPlan($tooMany); throw new RuntimeException('Expected candidate limit to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'candidate limit'),'candidate count limit is enforced'); }
    [$tooLarge]=checksumFixtureController($checksumRoot,$checksumBytes);
    $tooLarge->recordsByItem[42][0]['size']=33554433;
    try { multimediaPlan($tooLarge); throw new RuntimeException('Expected size limit to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'oversized Classic metadata'),'file size limit is enforced'); }
    [$overTime]=checksumFixtureController($checksumRoot,$checksumBytes);
    (new ReflectionProperty(IndexController::class,'pdfFallbackStarted'))->setValue($overTime,hrtime(true)-31000000000);
    try { multimediaPlan($overTime); throw new RuntimeException('Expected elapsed time limit to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'execution budget'),'execution time limit is enforced'); }
    [$overBytes]=checksumFixtureController($checksumRoot,$checksumBytes);
    (new ReflectionProperty(IndexController::class,'pdfFallbackBytes'))->setValue($overBytes,134217728);
    try { multimediaPlan($overBytes); throw new RuntimeException('Expected byte limit to block'); }
    catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'file read budget'),'aggregate read limit is enforced'); }
    [$limitedChecksum]=checksumFixtureController($checksumRoot,$checksumBytes);
    $limitedChecksum->rateLimited=true;
    try { multimediaPlan($limitedChecksum); throw new RuntimeException('Expected checksum source rate limit'); }
    catch (\ExpressExhibitImporter\Controller\SourceRateLimitException $e) { multimediaCheck(count($limitedChecksum->queries)===1,'checksum fallback stops immediately on 429'); }
    [$budgetController]=checksumFixtureController($checksumRoot,$checksumBytes);
    $budgetMethod=new ReflectionMethod(IndexController::class,'pdfFallbackRequestBudget');
    $requests=0;
    $syntheticRequest=function($host,$path,$ip) use (&$requests) {
        ++$requests;
        if ($requests===4) return ['status'=>200,'body'=>'[]'];
        return ['status'=>302,'location'=>'/api/files?item=42&page='.($requests+1).'&per_page=50'];
    };
    try {
        IndexController::fetchSource('example.omeka.net','/api/files?item=42&page=1&per_page=50',fn($host)=>'93.184.216.34',$syntheticRequest,fn()=>$budgetMethod->invoke($budgetController));
        IndexController::fetchSource('example.omeka.net','/api/files?item=42&page=5&per_page=50',fn($host)=>'93.184.216.34',$syntheticRequest,fn()=>$budgetMethod->invoke($budgetController));
        throw new RuntimeException('Expected HTTP request budget to block');
    } catch (RuntimeException $e) {
        multimediaCheck(str_contains($e->getMessage(),'source request budget') && $requests===8,'request budget counts redirect hops');
    }
    $imageBytes=str_repeat('x',8307);
    $imagePath=$checksumRoot.'/original/synthetic.jpg';
    if (file_put_contents($imagePath,$imageBytes)!==strlen($imageBytes)) throw new RuntimeException('Cannot create image checksum fixture.');
    try {
        [$jpeController]=checksumMixedImageAttachments($checksumRoot,$imageBytes);
        $jpePlan=syntheticMapPlan($jpeController);
        $jpeMediaBlock=array_values(array_filter($jpePlan['blocks'],fn($block)=>$block['o:layout']==='media'))[0];
        multimediaCheck(array_column($jpePlan['media_resolutions'],'remote_item_id')===[115,117,116]
            && array_column($jpePlan['media_resolutions'],'remote_file_id')===[9115,9117,9116]
            && array_column($jpePlan['media_resolutions'],'media_id')===[6115,6117,6116],
            'checksum resolution accepts a .jpe original with its .jpg derivative and preserves mixed JPEG/PNG attachment order');
        multimediaCheck(array_column(array_column($jpeMediaBlock['o:attachment'],'o:item'),'o:id')===[5115,5117,5116]
            && str_contains($jpePlan['media_resolutions'][0]['method'],'legacy MD5'),
            'uppercase .JPEG originals and .JPG derivatives resolve with checksum evidence without selecting derivatives as originals');
        [$ordinaryJpeController]=checksumMixedImageAttachments($checksumRoot,$imageBytes,false);
        $ordinaryJpePlan=syntheticMapPlan($ordinaryJpeController);
        multimediaCheck(array_column($ordinaryJpePlan['media_resolutions'],'remote_item_id')===[115,117,116]
            && $ordinaryJpePlan['media_resolutions'][0]['remote_file_id']===9115,
            'ordinary file-text attachments also resolve checksum-backed .jpe originals without map-specific routing');
        [$badJpeMime]=checksumMixedImageAttachments($checksumRoot,$imageBytes);
        $badJpeMime->recordsByItem[115][0]['mime_type']='image/png';
        try {
            syntheticMapPlan($badJpeMime);
            throw new RuntimeException('Expected JPEG MIME/filename mismatch to fail');
        } catch (MediaResolutionException $e) {
            multimediaCheck($e->status==='missing' && str_contains($e->getMessage(),'image media')
                && !str_contains($e->getMessage(),'map media'),
                'ordinary exhibit image MIME mismatches fail with image-specific diagnostics');
        }
        [$badJpeChecksum]=checksumMixedImageAttachments($checksumRoot,$imageBytes);
        $badJpeChecksum->recordsByItem[115][0]['authentication']=str_repeat('0',32);
        try {
            syntheticMapPlan($badJpeChecksum);
            throw new RuntimeException('Expected incorrect JPEG checksum to fail');
        } catch (RuntimeException $e) {
            multimediaCheck(str_contains($e->getMessage(),'checksum verification failed'),
                'incorrect Classic checksum blocks .jpe image resolution');
        }
        [$ambiguousJpeOwnership,$ambiguousJpeDatabase]=checksumMixedImageAttachments($checksumRoot,$imageBytes);
        $ambiguousJpePreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($ambiguousJpeOwnership,'example.omeka.net','/exhibits/show/synthetic/page','https://example.omeka.net');
        $ambiguousJpeDatabase->itemMappingsById[115][]=['item_id'=>9999];
        try {
            (new ReflectionMethod(IndexController::class,'plan'))->invoke($ambiguousJpeOwnership,$ambiguousJpePreview);
            throw new RuntimeException('Expected ambiguous JPEG ownership to fail');
        } catch (RuntimeException $e) {
            multimediaCheck(str_contains($e->getMessage(),'reverse item mapping'),
                'ambiguous reverse ownership blocks .jpe image resolution');
        }
        [$imageMap,$imageDb]=checksumMapGallery($checksumRoot,$imageBytes,32);
        $imagePlan=syntheticMapPlan($imageMap);
        multimediaCheck(count($imagePlan['map_resolutions'])===32 && count($imagePlan['media_resolutions'])===32
            && str_contains($imagePlan['media_resolutions'][0]['method'],'legacy MD5')
            && isset($imagePlan['map_resolutions'][0]['evidence_fingerprint']),'32 filename-backed markers and their separate gallery resolve with checksum evidence');
        multimediaCheck(count($imageMap->queries)===32 && (new ReflectionProperty(IndexController::class,'pdfFallbackBytes'))->getValue($imageMap)===32*8307
            && !array_filter($imageDb->queries,fn($query)=>str_contains($query[0],'FROM media m')),'marker and gallery reuse verified images and item metadata without candidate-parent discovery');
        if (file_put_contents($imagePath,str_repeat('y',8307))!==8307) throw new RuntimeException('Cannot change image fixture.');
        try { syntheticMapPlan($imageMap); throw new RuntimeException('Expected changed image to fail'); }
        catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'checksum verification failed'),'a new plan rechecks physical image integrity instead of reusing stale checksum evidence'); }
        [$changedImage]=checksumMapGallery($checksumRoot,str_repeat('y',8307),32);
        $changedImagePlan=syntheticMapPlan($changedImage);
        multimediaCheck($changedImagePlan['fingerprint']!==$imagePlan['fingerprint'],'changed verified image evidence changes the creation fingerprint');
        if (file_put_contents($imagePath,$imageBytes)!==8307) throw new RuntimeException('Cannot restore image fixture.');
        [$badImageMd5]=checksumMapGallery($checksumRoot,$imageBytes);
        $badImageMd5->recordsByItem[1001][0]['authentication']=str_repeat('0',32);
        try { syntheticMapPlan($badImageMd5); throw new RuntimeException('Expected bad image MD5 to fail'); }
        catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'checksum verification failed'),'incorrect Classic image MD5 is blocked'); }
        [$badImageSha,,$badImageApi]=checksumMapGallery($checksumRoot,$imageBytes);
        $badImageApi->items[5001]->media()[0]->hash=str_repeat('0',64);
        try { syntheticMapPlan($badImageSha); throw new RuntimeException('Expected bad image SHA to fail'); }
        catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'checksum verification failed'),'incorrect local image SHA-256 is blocked'); }
        [$badImageSize]=checksumMapGallery($checksumRoot,$imageBytes);
        $badImageSize->recordsByItem[1001][0]['size']=8308;
        try { syntheticMapPlan($badImageSize); throw new RuntimeException('Expected bad image size to fail'); }
        catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'size'),'inconsistent image size is blocked'); }
        [$badImageMime,,$badImageMimeApi]=checksumMapGallery($checksumRoot,$imageBytes);
        $wrongMimeMedia=new ChecksumFixtureMedia(8001,'synthetic-1001.jpg',$badImageMimeApi->items[5001],'image/png');
        $wrongMimeMedia->fileName='synthetic.jpg'; $wrongMimeMedia->hash=hash('sha256',$imageBytes); $wrongMimeMedia->length=8307;
        $badImageMimeApi->items[5001]->setMedia([$wrongMimeMedia]);
        try { syntheticMapPlan($badImageMime); throw new RuntimeException('Expected bad image MIME to fail'); }
        catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'MIME'),'inconsistent local image MIME is blocked'); }
        [$badImageMapping,$badImageDb]=checksumMapGallery($checksumRoot,$imageBytes);
        $badImageDb->pdfMappingsById[5001]=[['remote_id'=>1002]];
        try { syntheticMapPlan($badImageMapping); throw new RuntimeException('Expected wrong image mapping to fail'); }
        catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'mapping'),'contradictory image parent mapping is blocked'); }
        [$badImageReverse,$badImageReverseDb]=checksumMapGallery($checksumRoot,$imageBytes);
        $badImageReverseDb->itemMappingsById[1001][]=['item_id'=>9999];
        try { syntheticMapPlan($badImageReverse); throw new RuntimeException('Expected ambiguous reverse mapping to fail'); }
        catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'mapping'),'ambiguous image reverse mapping is blocked'); }
        [$badImageOriginal]=checksumMapGallery($checksumRoot,$imageBytes);
        $badImageOriginal->recordsByItem[1001][0]['file_urls']['original']=[];
        try { syntheticMapPlan($badImageOriginal); throw new RuntimeException('Expected missing original URL to fail'); }
        catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'original URLs'),'missing Classic original URL is blocked'); }
        [$badImageUrl]=checksumMapGallery($checksumRoot,$imageBytes);
        $badImageUrl->recordsByItem[1001][0]['file_urls']['thumbnail']='https://example.omeka.net/files/square_thumbnails/other.jpg';
        multimediaFailure(fn()=>syntheticMapPlan($badImageUrl),'missing','a checksum cannot substitute for the Classic thumbnail URL association');
        [$duplicateImage]=checksumMapGallery($checksumRoot,$imageBytes);
        $duplicateRecord=$duplicateImage->recordsByItem[1001][0]; $duplicateRecord['id']=99999;
        $duplicateImage->recordsByItem[1001][]=$duplicateRecord;
        multimediaFailure(fn()=>syntheticMapPlan($duplicateImage),'ambiguous','duplicate Classic image URL associations are blocked');
        [$duplicateImageLocal,,$duplicateImageApi]=checksumMapGallery($checksumRoot,$imageBytes);
        $imageItem=$duplicateImageApi->items[5001];
        $imageItem->setMedia([$imageItem->media()[0],new MultimediaMedia(8999,'synthetic-1001.jpg',$imageItem,'image/jpeg')]);
        multimediaFailure(fn()=>syntheticMapPlan($duplicateImageLocal),'ambiguous','duplicate local image filenames are blocked');
        [$imageOverBytes]=checksumMapGallery($checksumRoot,$imageBytes);
        (new ReflectionProperty(IndexController::class,'pdfFallbackBytes'))->setValue($imageOverBytes,134217728);
        try { syntheticMapPlan($imageOverBytes); throw new RuntimeException('Expected image read budget to fail'); }
        catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'file read budget'),'images share the cumulative checksum byte budget'); }
        [$imageOverTime]=checksumMapGallery($checksumRoot,$imageBytes);
        (new ReflectionProperty(IndexController::class,'imageChecksumElapsed'))->setValue($imageOverTime,30000000000);
        try { syntheticMapPlan($imageOverTime); throw new RuntimeException('Expected image time budget to fail'); }
        catch (RuntimeException $e) { multimediaCheck(str_contains($e->getMessage(),'execution budget'),'cumulative image checksum time is bounded'); }
    } finally {
        if (is_file($imagePath)) unlink($imagePath);
    }
} finally {
    if (is_file($checksumPath)) unlink($checksumPath);
    rmdir($checksumRoot.'/original');
    rmdir($checksumRoot);
}

[$rotatedController]=objectFixtureController();
$rotatedController->html=str_replace('SIGNATURE_VALUE','ROTATED_SIGNATURE',$rotatedController->html);
[$rotatedPreview,$rotatedPlan]=multimediaPlan($rotatedController);
multimediaCheck($rotatedPlan['fingerprint']===$objectPlan['fingerprint'] && !str_contains(json_encode($rotatedPreview),'ROTATED_SIGNATURE'),'rotating object signing parameters leaves the planned fingerprint stable');
[$objectBatch]=objectFixtureController();
$objectBatch->pages=[
    '/exhibits/show/synthetic'=>'<h1>Synthetic exhibit</h1><div id="content"><p>Introduction.</p><a href="/exhibits/show/synthetic/album">Album</a></div>',
    '/exhibits/show/synthetic/album'=>$objectBatch->html,
];
$batchMethod=new ReflectionMethod(IndexController::class,'batchPlan');
$firstObjectBatch=$batchMethod->invoke($objectBatch,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
$objectBatch->pages['/exhibits/show/synthetic/album']=str_replace('SIGNATURE_VALUE','ROTATED_SIGNATURE',$objectBatch->html);
$secondObjectBatch=$batchMethod->invoke($objectBatch,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
multimediaCheck(!$firstObjectBatch['blocked'] && $firstObjectBatch['fingerprint']===$secondObjectBatch['fingerprint'] && !str_contains(json_encode($secondObjectBatch),'ROTATED_SIGNATURE'),'batch fingerprint and diagnostics ignore rotated object signing parameters');
[$changedObject]=objectFixtureController();
$changedObject->html=str_replace('Second narrative paragraph.','Changed narrative paragraph.',$changedObject->html);
[, $changedObjectPlan]=multimediaPlan($changedObject);
multimediaCheck($changedObjectPlan['fingerprint']!==$objectPlan['fingerprint'],'object-page fingerprint still changes when preserved content changes');
[$unsafeObjectCaption]=objectFixtureController();
$unsafeObjectCaption->html=str_replace('<p>Synthetic album caption.</p>','<p onclick="evil()">Synthetic <strong>album</strong> <a href="javascript:evil()">caption</a><script>evil()</script></p>',$unsafeObjectCaption->html);
[, $unsafeObjectPlan]=multimediaPlan($unsafeObjectCaption);
$sanitizedObjectCaption=$unsafeObjectPlan['blocks'][1]['o:attachment'][0]['o:caption'];
multimediaCheck(str_contains($sanitizedObjectCaption,'<strong>album</strong>') && !preg_match('~onclick|javascript:|script|evil\\(\\)~i',$sanitizedObjectCaption),'object captions use the existing safe HTML sanitizer');

[$missingObjectMapping,$missingObjectDb]=objectFixtureController();
$missingObjectDb->pdfMappings=[];
multimediaFailure(fn()=>multimediaPlan($missingObjectMapping),'missing','object PDF requires a source-specific parent mapping');
multimediaCheck($missingObjectMapping->queries===[],'missing object mapping blocks before any Files API requests');
[$ambiguousObject,$ambiguousObjectDb]=objectFixtureController();
$ambiguousObjectDb->localPdfCandidates[]=['media_id'=>1904,'item_id'=>701,'source'=>'https://storage.example.invalid/archive/files/album.pdf','media_type'=>'application/pdf'];
multimediaFailure(fn()=>multimediaPlan($ambiguousObject),'ambiguous','multiple exact object PDF media matches block import');
[$ambiguousObjectFile]=objectFixtureController();
$ambiguousObjectFile->recordsByItem[42][]=pdfRecord('application/pdf','https://storage.example.invalid/archive/files/album.pdf','https://storage.example.invalid/archive/files/album.pdf',42,902);
multimediaFailure(fn()=>multimediaPlan($ambiguousObjectFile),'ambiguous','multiple exact Classic file matches block object import');
[$objectWrongMime]=objectFixtureController();
$objectWrongMime->recordsByItem[42][0]['mime_type']='image/jpeg';
multimediaFailure(fn()=>multimediaPlan($objectWrongMime),'missing','object PDF requires verified Classic PDF MIME');
[$objectWrongOwner]=objectFixtureController();
$objectWrongOwner->recordsByItem[42][0]['item']['id']=110;
multimediaFailure(fn()=>multimediaPlan($objectWrongOwner),'missing','object PDF requires verified Classic parent ownership');
[$objectWrongLocalOwner,,$objectOwnerApi]=objectFixtureController();
$objectOwnerApi->items[700]->setMedia([new MultimediaMedia(1903,'https://storage.example.invalid/archive/files/album.pdf',new MultimediaItem(999),'application/pdf')]);
try {
    multimediaPlan($objectWrongLocalOwner);
    throw new RuntimeException('FAIL: object PDF with wrong local owner was accepted');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'ownership'),'object PDF requires verified local media ownership');
}
[$objectRateLimited]=objectFixtureController();
$objectRateLimited->rateLimited=true;
try {
    multimediaPlan($objectRateLimited);
    throw new RuntimeException('FAIL: object PDF rate limit was ignored');
} catch (\ExpressExhibitImporter\Controller\SourceRateLimitException $e) {
    multimediaCheck(count($objectRateLimited->queries)===1,'object PDF preserves rate-limit errors without further source requests');
}
foreach ([
    'mismatched fallback URL'=>fn($html)=>str_replace('href="https://storage.example.invalid/archive/files/album.pdf?Signature=SIGNATURE_VALUE','href="https://storage.example.invalid/archive/files/other.pdf?Signature=SIGNATURE_VALUE',$html),
    'different fallback signature'=>fn($html)=>str_replace('href="https://storage.example.invalid/archive/files/album.pdf?Signature=SIGNATURE_VALUE','href="https://storage.example.invalid/archive/files/album.pdf?Signature=OTHER',$html),
    'unsupported object type'=>fn($html)=>str_replace('type="application/pdf"','type="video/mp4"',$html),
    'missing fallback link'=>fn($html)=>str_replace('<a href="https://storage.example.invalid/archive/files/album.pdf?Signature=SIGNATURE_VALUE&amp;Expires=123">Synthetic album.pdf</a>','',$html),
    'multiple fallback links'=>fn($html)=>str_replace('Synthetic album.pdf</a>','Synthetic album.pdf</a><a href="https://storage.example.invalid/archive/files/album.pdf?Signature=SIGNATURE_VALUE&amp;Expires=123">Duplicate</a>',$html),
    'nested active fallback'=>fn($html)=>str_replace('Synthetic album.pdf</a>','<iframe src="https://example.invalid"></iframe></a>',$html),
    'unsafe PDF URL'=>fn($html)=>str_replace('https://storage.example.invalid/archive/files/album.pdf','http://storage.example.invalid/archive/files/album.pdf',$html),
] as $label=>$change) {
    [$rejectedObject]=objectFixtureController();
    $rejectedObject->html=$change($rejectedObject->html);
    try {
        multimediaPlan($rejectedObject);
        throw new RuntimeException('FAIL: '.$label.' was accepted');
    } catch (RuntimeException $e) {
        multimediaCheck(str_contains($e->getMessage(),'Unsupported OBJECT attachment') && !str_contains($e->getMessage(),'SIGNATURE_VALUE') && !str_contains($e->getMessage(),'OTHER'),$label.' is blocked without disclosing signatures');
    }
}
[$privateObject]=objectFixtureController();
$privateObject->html=str_replace('type="application/pdf"','type="video/mp4" title="https://example.invalid/file?signature=HIDDEN_TITLE"',$privateObject->html);
$privateObject->html=str_replace('Synthetic album.pdf</a>','https://example.invalid/file?signature=HIDDEN_TEXT</a>',$privateObject->html);
$privatePreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($privateObject,'example.omeka.net','/exhibits/show/synthetic/multimedia','https://example.omeka.net');
multimediaCheck(!str_contains(json_encode($privatePreview),'SIGNATURE_VALUE') && !str_contains(json_encode($privatePreview),'HIDDEN_TITLE') && !str_contains(json_encode($privatePreview),'HIDDEN_TEXT'),'unsupported object diagnostics omit signed URLs and untrusted fallback content');
[$objectInCaption]=objectFixtureController();
$objectInCaption->html=str_replace('First image caption.</figcaption>','First image caption.<object type="application/pdf" data="https://storage.example.invalid/archive/files/album.pdf"><a href="https://storage.example.invalid/archive/files/album.pdf">PDF</a></object></figcaption>',$objectInCaption->html);
try {
    multimediaPlan($objectInCaption);
    throw new RuntimeException('FAIL: object inside a caption was silently discarded');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'Unsupported OBJECT attachment'),'objects inside captions remain blocked');
}
[$ambiguousCaption]=objectFixtureController();
$ambiguousCaption->html=str_replace('<p>Synthetic album caption.</p>','<p>Synthetic album caption.</p></div><div class="exhibit-item-caption">Second caption',$ambiguousCaption->html);
try {
    multimediaPlan($ambiguousCaption);
    throw new RuntimeException('FAIL: ambiguous object captions were accepted');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'Ambiguous caption'),'ambiguous object captions block import');
}
[$outOfOrderObject]=objectFixtureController();
$outOfOrderObject->html=str_replace('<div class="exhibit-items left fullsize captions-center">','<p>Text before the object.</p><div class="exhibit-items left fullsize captions-center">',$outOfOrderObject->html);
try {
    multimediaPlan($outOfOrderObject);
    throw new RuntimeException('FAIL: reordered object layout was accepted');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'content order cannot be preserved safely'),'an object after narrative in the same block is blocked rather than reordered');
}
foreach (["LF"=>"\n","CRLF"=>"\r\n"] as $lineEndingName=>$lineEnding) {
    [$standaloneObject]=objectFixtureController();
    $lfFixture=str_replace(["\r\n","\r"],"\n",$standaloneObject->html);
    $standaloneObject->html=str_replace("\n",$lineEnding,$lfFixture);
    [, $baselinePlan]=multimediaPlan($standaloneObject);
    multimediaCheck(array_column($baselinePlan['blocks'],'o:layout')===['pageTitle','media','html','media'] && array_column($baselinePlan['media_resolutions'],'remote_item_id')===[42,110,109,108],$lineEndingName.' fixture preserves verified PDF and gallery extraction');
    $insertions=0;
    $modified=preg_replace_callback('~</div>(\r\n|\n|\r)</body>~',fn($match)=>'<object type="image/svg+xml" data="https://example.invalid/a.svg"></object></div>'.$match[1].'</body>',$standaloneObject->html,-1,$insertions);
    multimediaCheck(is_string($modified) && $insertions===1,$lineEndingName.' fixture contains one standalone object insertion point');
    $standaloneObject->html=$modified;
    $doc=new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">'.$modified,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
    $xpath=new DOMXPath($doc);
    multimediaCheck($xpath->query('//*[@id="exhibit-blocks"]/object[@type="image/svg+xml"]')->length===1,$lineEndingName.' fixture contains the object outside all content blocks');
    $standalonePreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($standaloneObject,'example.omeka.net','/exhibits/show/synthetic/multimedia','https://example.omeka.net');
    multimediaCheck(count($standalonePreview['standalone_attachments'])===1 && $standalonePreview['standalone_attachments'][0]['type']==='object',$lineEndingName.' standalone object is detected in preflight');
    $failure=null;
    try {
        (new ReflectionMethod(IndexController::class,'plan'))->invoke($standaloneObject,$standalonePreview);
    } catch (RuntimeException $e) {
        $failure=$e;
    }
    multimediaCheck($failure!==null && str_contains($failure->getMessage(),'outside a recognized content block'),$lineEndingName.' standalone objects cannot be silently discarded');
}
[$landingObject]=objectFixtureController();
$landingHtml=str_replace('id="exhibit-blocks"','id="content"',$landingObject->html);
$landingObject->pages=['/exhibits/show/synthetic'=>$landingHtml.'<a href="/exhibits/show/synthetic/album">Album</a>', '/exhibits/show/synthetic/album'=>'<h1>Album</h1><div id="exhibit-blocks"><div class="exhibit-block layout-text"><p>Text.</p></div></div>'];
$landingBatch=$batchMethod->invoke($landingObject,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
multimediaCheck($landingBatch['blocked'] && str_contains($landingBatch['rows'][0]['error'],'cannot preserve PDF object attachments'),'landing-page paragraph extraction cannot silently discard PDF objects');
$mixedItem=new MultimediaItem(700);
$mixedItem->setMedia([
    new MultimediaMedia(1902,'https://example.omeka.net/files/original/synthetic-manual.pdf',$mixedItem,'application/pdf'),
    new MultimediaMedia(1901,'https://example.omeka.net/files/original/synthetic-image.jpg',$mixedItem,'image/jpeg'),
]);
$mixedController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi($mixedItem));
$mixedController->records=[
    ['id'=>9201,'item'=>['id'=>42],'mime_type'=>'application/pdf','original_filename'=>'synthetic-manual.pdf','file_urls'=>['original'=>'https://example.omeka.net/files/original/synthetic-manual.pdf']],
    ['id'=>9202,'item'=>['id'=>42],'mime_type'=>'image/jpeg','original_filename'=>'synthetic-image.jpg','file_urls'=>['original'=>'https://example.omeka.net/files/original/synthetic-image.jpg','thumbnail'=>'https://example.omeka.net/files/thumbnails/synthetic-image.jpg']],
];
$mixedController->html='<h1>Mixed standard file layout</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file"><div class="exhibit-items left"><div class="exhibit-item"><a href="/items/show/42">Associated document</a><iframe title="Synthetic PDF" src="https://example.omeka.net/files/original/synthetic-manual.pdf"></iframe><div class="exhibit-item-caption"><p>Document caption.</p></div></div><div class="exhibit-item"><a href="/items/show/42"><img src="https://example.omeka.net/files/thumbnails/synthetic-image.jpg" alt="Synthetic photograph"></a><div class="exhibit-item-caption"><p>Image caption.</p></div></div></div><p>Mixed narrative is preserved.</p></div></div>';
[$mixedPreview,$mixedPlan]=multimediaPlan($mixedController);
$mixedAttachments=$mixedPreview['blocks'][0]['attachments'];
multimediaCheck(array_column($mixedAttachments,'type')===['pdf','image'],'standard layout-file supports mixed PDF and image attachments in source order');
multimediaCheck(array_column($mixedAttachments,'caption')===['<p>Document caption.</p>','<p>Image caption.</p>'],'mixed standard attachments retain their associated captions');
multimediaCheck(array_column($mixedPlan['media_resolutions'],'media_id')===[1902,1901] && array_column($mixedPlan['media_resolutions'],'type')===['pdf','image'],'mixed native media attachments preserve verified source order and type');
multimediaCheck(str_contains(implode("\n",array_map(fn($block)=>$block['o:layout']==='html'?$block['o:data']['html']:'',$mixedPlan['blocks'])),'Mixed narrative is preserved.'),'mixed native media blocks preserve surrounding narrative');

$pdfOnlyItem=new MultimediaItem(700);
$pdfOnlyItem->setMedia([new MultimediaMedia(1903,'https://example.omeka.net/files/original/pdf-only.pdf',$pdfOnlyItem,'application/pdf')]);
$pdfOnlyController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi($pdfOnlyItem));
$pdfOnlyController->records=[pdfRecord('application/pdf','pdf-only.pdf','https://example.omeka.net/files/original/pdf-only.pdf',42,9203)];
$pdfOnlyController->html='<h1>PDF-only standard file layout</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file"><div class="exhibit-items"><div class="exhibit-item"><a href="/items/show/42">Associated PDF</a><iframe title="PDF-only document" src="https://example.omeka.net/files/original/pdf-only.pdf"></iframe><div class="exhibit-item-caption"><p>PDF-only caption.</p></div></div></div><p>PDF-only narrative.</p></div></div>';
[$pdfOnlyPreview,$pdfOnlyPlan]=multimediaPlan($pdfOnlyController);
multimediaCheck(count($pdfOnlyPreview['blocks'][0]['attachments'])===1 && $pdfOnlyPlan['media_resolutions'][0]['type']==='pdf','standard layout-file supports PDF-only content with a native verified PDF media attachment');

$derivativeItem=new MultimediaItem(700);
$derivativeItem->setMedia([new MultimediaMedia(1950,'https://example.omeka.net/files/original/AllGenderBathrooms.pdf',$derivativeItem,'application/pdf')]);
$derivativeController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi($derivativeItem));
$derivativeController->records=[['id'=>122,'item'=>['id'=>100],'mime_type'=>'application/pdf','original_filename'=>'AllGenderBathrooms.pdf','file_urls'=>['original'=>'https://example.omeka.net/files/original/AllGenderBathrooms.pdf','thumbnail'=>'https://example.omeka.net/files/thumbnails/AllGenderBathrooms.jpg']]];
$derivativeController->html='<h1>JPEG derivative of PDF original</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file"><div class="exhibit-items"><div class="exhibit-item"><a href="/items/show/100"><img src="https://example.omeka.net/files/thumbnails/AllGenderBathrooms.jpg" alt="All-gender bathrooms document"></a><div class="exhibit-item-caption"><p>Document caption.</p></div></div></div><p>Document narrative.</p></div></div>';
[,$derivativePlan]=multimediaPlan($derivativeController);
multimediaCheck($derivativePlan['media_resolutions'][0]['media_id']===1950 && $derivativePlan['media_resolutions'][0]['type']==='pdf','Classic PDF MIME and original-file metadata identify a PDF attachment whose HTML derivative is JPEG');
$missingDerivativeController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$missingDerivativeController->records=$derivativeController->records;
$missingDerivativeController->html=$derivativeController->html;
multimediaFailure(fn()=>multimediaPlan($missingDerivativeController),'missing','a JPEG derivative cannot bypass missing local PDF media safeguards');
$unverifiedDerivativeItem=new MultimediaItem(700);
$unverifiedDerivativeItem->setMedia([new MultimediaMedia(1951,'https://example.omeka.net/files/original/AllGenderBathrooms.pdf',$unverifiedDerivativeItem,'application/pdf')]);
$unverifiedDerivativeController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi($unverifiedDerivativeItem));
$unverifiedDerivativeController->records=[];
$unverifiedDerivativeController->html=$derivativeController->html;
try {
    multimediaPlan($unverifiedDerivativeController);
    throw new RuntimeException('FAIL: local PDF was accepted without matching Classic original metadata');
} catch (MediaResolutionException $e) {
    multimediaCheck($e->mediaType==='pdf' && $e->status==='missing','an image thumbnail cannot resolve local PDF media without verified Classic metadata');
}

$externalMarkup='<h1>External narrative images</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file-text"><p>Before images.</p>';
for ($i=1;$i<=10;$i++) $externalMarkup.='<a href="https://photos.example.invalid/image-'.$i.'.jpg"><img src="https://photos.example.invalid/thumb-'.$i.'.jpg" alt="Contributor '.$i.'"></a>';
$externalMarkup.='<figure><img src="https://photos.example.invalid/unlinked.jpg" alt="Contributor without link"><figcaption>External figure caption remains.</figcaption></figure><p>After images.</p></div></div>';
$externalController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$externalController->html=$externalMarkup;
[$externalPreview,$externalPlan]=multimediaPlan($externalController);
$externalBlock=$externalPreview['blocks'][0];
$externalHtml=implode("\n",array_map(fn($block)=>$block['o:layout']==='html'?$block['o:data']['html']:'',$externalPlan['blocks']));
multimediaCheck(count($externalBlock['external_images'])===11 && count($externalBlock['images'])===0 && count($externalBlock['attachments'])===0,'all eleven external narrative images, including an unlinked image, are distinguished from archival attachments');
multimediaCheck(substr_count($externalHtml,'External image not imported:')===11 && strpos($externalHtml,'Before images.')<strpos($externalHtml,'Contributor 1') && strpos($externalHtml,'Contributor 10')<strpos($externalHtml,'Contributor without link') && strpos($externalHtml,'Contributor without link')<strpos($externalHtml,'After images.'),'external images receive disclosed accessible fallbacks in original content order');
multimediaCheck(str_contains($externalHtml,'External figure caption remains.'),'external image fallback preserves its surrounding narrative caption');
multimediaCheck(substr_count($externalHtml,'<a href=')===10 && !preg_match('~<a href="[^"]*">\s*</a>~',$externalHtml) && $externalController->queries===[],'external image links remain nonempty and no external image is fetched');
$ambiguousImageController=new MultimediaController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$ambiguousImageController->html='<h1>Ambiguous archival image</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file"><div class="exhibit-item"><img src="https://example.omeka.net/files/thumbnails/unlinked.jpg" alt="Unlinked archival image"></div><p>Narrative.</p></div></div>';
$ambiguousImagePreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($ambiguousImageController,'example.omeka.net','/exhibits/show/synthetic/ambiguous-image','https://example.omeka.net');
multimediaCheck(count($ambiguousImagePreview['blocks'][0]['ambiguous_images'])===1,'images in archival item containers without verified item associations are not downgraded to narrative images');
try {
    (new ReflectionMethod(IndexController::class,'plan'))->invoke($ambiguousImageController,$ambiguousImagePreview);
    throw new RuntimeException('FAIL: ambiguous archival image was accepted as an external narrative image');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'no verified item association'),'unresolved archival image attachment blocks creation');
}

$archivalAndExternalItem=new MultimediaItem(700);
$archivalAndExternalItem->setMedia([new MultimediaMedia(1960,'https://example.omeka.net/files/original/archival-photo.jpg',$archivalAndExternalItem,'image/jpeg')]);
$archivalAndExternal=new MultimediaController(new MultimediaDatabase(),new MultimediaApi($archivalAndExternalItem));
$archivalAndExternal->records=[['id'=>9301,'item'=>['id'=>42],'mime_type'=>'image/jpeg','original_filename'=>'archival-photo.jpg','file_urls'=>['original'=>'https://example.omeka.net/files/original/archival-photo.jpg','thumbnail'=>'https://example.omeka.net/files/thumbnails/archival-photo.jpg']]];
$archivalAndExternal->html='<h1>Archival and narrative imagery</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file"><p>Introduction.</p><a href="/items/show/42"><img src="https://example.omeka.net/files/thumbnails/archival-photo.jpg" alt="Archival photograph"></a><p><a href="https://photos.example.invalid/external.jpg"><img src="https://photos.example.invalid/external-thumb.jpg" alt="External narrative photograph"></a></p><p>Closing narrative.</p></div></div>';
[$archivalPreview,$archivalPlan]=multimediaPlan($archivalAndExternal);
$archivalHtml=implode("\n",array_map(fn($block)=>$block['o:layout']==='html'?$block['o:data']['html']:'',$archivalPlan['blocks']));
multimediaCheck(count($archivalPreview['blocks'][0]['attachments'])===1 && count($archivalPreview['blocks'][0]['external_images'])===1 && $archivalPlan['media_resolutions'][0]['media_id']===1960,'a verified archival attachment is resolved alongside a separately disclosed external narrative image');
multimediaCheck(str_contains($archivalHtml,'External image not imported: External narrative photograph.') && str_contains($archivalHtml,'Closing narrative.'),'external image fallback does not discard adjacent narrative or the archival attachment');

$landingController=new MultimediaBatchController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$landingController->pages['/exhibits/show/synthetic']='<h1>Synthetic history</h1><div id="content"><nav><a href="/exhibits/show/synthetic/child">Child page navigation</a></nav><p>Introductory <strong>formatted</strong> narrative.</p><h2>Credits</h2><p>Curatorial credit and attribution.</p><p><img src="https://photos.example.invalid/landing.jpg" alt="External landing illustration"></p><footer>Theme footer.</footer></div>';
$landingController->pages['/exhibits/show/synthetic/child']='<h1>Child page</h1><div id="exhibit-blocks"><div class="exhibit-block layout-text"><p>Child narrative.</p></div></div>';
$landingBatch=(new ReflectionMethod(IndexController::class,'batchPlan'))->invoke($landingController,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1);
$landingHtml=$landingBatch['rows'][0]['plan']['blocks'][1]['o:data']['html'];
multimediaCheck(!$landingBatch['blocked'] && str_contains($landingHtml,'<strong>formatted</strong>') && str_contains($landingHtml,'Curatorial credit and attribution.'),'landing extraction preserves formatted narrative and credits');
multimediaCheck(!str_contains($landingHtml,'Child page navigation') && !str_contains($landingHtml,'Theme footer') && str_contains($landingHtml,'External image not imported: External landing illustration.'),'landing extraction excludes theme navigation and footer while disclosing external images');
$landingChoiceBatch=(new ReflectionMethod(IndexController::class,'batchPlan'))->invoke($landingController,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1,[hash('sha256','/exhibits/show/synthetic')=>[0=>1781]]);
multimediaCheck($landingChoiceBatch['blocked'] && str_contains($landingChoiceBatch['rows'][0]['error'],'does not belong to an attachment'),'landing pages reject irrelevant equivalent media selections');
try {
    (new ReflectionMethod(IndexController::class,'batchPlan'))->invoke($landingController,'example.omeka.net','/exhibits/show/synthetic','https://example.omeka.net',1,'invalid');
    throw new RuntimeException('FAIL: batch accepted non-array equivalent media selections');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'selections are invalid'),'batch selections reject a malformed outer value');
}

$emptyExhibitionController=new MultimediaBatchController(new MultimediaDatabase(),new MultimediaApi(new MultimediaItem(700)));
$emptyExhibitionController->pages['/exhibits/show/empty']=file_get_contents(__DIR__.'/fixtures/empty-exhibit-blocks.html');
try {
    (new ReflectionMethod(IndexController::class,'batchPlan'))->invoke($emptyExhibitionController,'example.omeka.net','/exhibits/show/empty','https://example.omeka.net',1);
    throw new RuntimeException('FAIL: structurally empty exhibition passed batch preflight');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'structurally empty') && str_contains($e->getMessage(),'Verify the source manually'),'empty exhibition diagnostic distinguishes an apparently empty exhibition from discovery uncertainty');
}

$pdfRoot=tempnam(sys_get_temp_dir(),'eei-prod-pdf-');
if ($pdfRoot===false || !unlink($pdfRoot) || !mkdir($pdfRoot) || !mkdir($pdfRoot.'/original')) throw new RuntimeException('Cannot create isolated production-PDF checksum fixture.');
$productionPdfBytes="%PDF-1.4\nJacinto production fixture.\n%%EOF\n";
$pdfFilename='Jacinto_Rita_Barnum.pdf';
if (file_put_contents($pdfRoot.'/original/whilkut.pdf',$productionPdfBytes)!==strlen($productionPdfBytes)) throw new RuntimeException('Cannot create production-PDF checksum fixture.');
$pdfItem=new MultimediaItem(4244);
$pdfMedia=new ChecksumFixtureMedia(4249,$pdfFilename,$pdfItem,'application/pdf');
$pdfMedia->fileName='whilkut.pdf'; $pdfMedia->hash=hash('sha256',$productionPdfBytes); $pdfMedia->length=strlen($productionPdfBytes);
$pdfItem->setMedia([$pdfMedia]);
$pdfDb=new ObjectFixtureDatabase();
$pdfDb->localPdfCandidates=[['media_id'=>4249,'item_id'=>4244,'source'=>$pdfFilename,'media_type'=>'application/pdf']];
$pdfDb->pdfMappingsById=[4244=>[['remote_id'=>79]]];
$pdfDb->itemMappingsById=[79=>[['item_id'=>4244]]];
$pdfDb->candidateOwners[79]=[['item_id'=>4244]];
$pdfApi=new ObjectFixtureApi();
$pdfApi->items[4244]=$pdfItem;
$pdfController=new MultimediaController($pdfDb,$pdfApi);
$pdfController->records=[[
    'id'=>82,'item'=>['id'=>79],'mime_type'=>'application/pdf','original_filename'=>$pdfFilename,
    'stored'=>true,'size'=>strlen($productionPdfBytes),'authentication'=>hash('md5',$productionPdfBytes),
    'file_urls'=>['original'=>'https://d1234567890.cloudfront.net/1fad4beedfaf9a434b74096132f52b22.pdf']
]];
$pdfController->html='<h1>Fall of the Whilkut</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file-text"><div class="exhibit-items left fullsize captions-center"><iframe title="Additional Information" src="https://d1234567890.cloudfront.net/1fad4beedfaf9a434b74096132f52b22.pdf"></iframe><div class="exhibit-item-caption">Additional information.</div></div><p>Narrative.</p></div></div>';
(new ReflectionProperty(IndexController::class,'fileStore'))->setValue($pdfController,new \Omeka\File\Store\Local($pdfRoot));
[$productionPdfPreview,$productionPdfPlan]=multimediaPlan($pdfController);
$productionPdfMedia=array_values(array_filter($productionPdfPlan['blocks'],fn($block)=>$block['o:layout']==='media'));
multimediaCheck(count($productionPdfPreview['blocks'][0]['attachments'])===1,'CloudFront PdfEmbed without an item link is extracted as a PDF attachment');
multimediaCheck($productionPdfMedia[0]['o:attachment'][0]['o:item']['o:id']===4244 && $productionPdfMedia[0]['o:attachment'][0]['o:media']['o:id']===4249,'CloudFront PDF source resolves to the mapped local item and media by provenance and checksum');
multimediaCheck(str_contains($productionPdfPlan['media_resolutions'][0]['method'],'MD5') && str_contains($productionPdfPlan['media_resolutions'][0]['method'],'SHA-256'),'filename-backed PDF resolution reports verified legacy MD5 and local SHA-256 evidence');

$mapPdfBytes="%PDF-1.4\nVerified map document fixture.\n%%EOF\n";
if (file_put_contents($pdfRoot.'/original/map-document.pdf',$mapPdfBytes)!==strlen($mapPdfBytes)) throw new RuntimeException('Cannot create map-document checksum fixture.');
[$mapPdfController,,$mapPdfApi]=syntheticMapGallery(1,1);
$mapPdfItem=$mapPdfApi->items[5001];
$mapPdfFilename='Bloody-Island-Media-Coverage.pdf';
$mapPdfMedia=new ChecksumFixtureMedia(5445,$mapPdfFilename,$mapPdfItem,'application/pdf');
$mapPdfMedia->fileName='map-document.pdf';
$mapPdfMedia->hash=hash('sha256',$mapPdfBytes);
$mapPdfMedia->length=strlen($mapPdfBytes);
$mapPdfItem->setMedia([$mapPdfMedia]);
$mapPdfDb=(new ReflectionProperty(IndexController::class,'db'))->getValue($mapPdfController);
$mapPdfDb->pdfMappingsById=[5001=>[['remote_id'=>1001]]];
$mapPdfUrl='https://d1234567890.cloudfront.net/27281/archive/files/25.pdf?X-Amz-Credential=SYNTHETIC&X-Amz-Signature=SYNTHETIC';
$mapPdfThumbnail='https://example.omeka.net/files/square_thumbnails/synthetic-1001.jpg';
$mapPdfController->recordsByItem[1001]=[[
    'id'=>25,'item'=>['id'=>1001],'mime_type'=>'application/pdf','original_filename'=>$mapPdfFilename,
    'stored'=>true,'size'=>strlen($mapPdfBytes),'authentication'=>hash('md5',$mapPdfBytes),
    'file_urls'=>['thumbnail'=>$mapPdfThumbnail,'original'=>$mapPdfUrl],
]];
(new ReflectionProperty(IndexController::class,'fileStore'))->setValue($mapPdfController,new \Omeka\File\Store\Local($pdfRoot));
$mapPdfPlan=syntheticMapPlan($mapPdfController);
$mapPdfMediaBlocks=array_values(array_filter($mapPdfPlan['blocks'],fn($block)=>$block['o:layout']==='media'));
$mapPdfList=implode("\n",array_map(fn($block)=>$block['o:layout']==='html'?$block['o:data']['html']:'',$mapPdfPlan['blocks']));
$mapPdfFeatures=json_decode(array_values(array_filter($mapPdfPlan['blocks'],fn($block)=>$block['o:layout']==='mappingMap'))[0]['o:data']['overlays'][0]['geojson'],true,16,JSON_THROW_ON_ERROR)['features'];
multimediaCheck(
    $mapPdfPlan['map_resolutions'][0]['type']==='pdf'
        && $mapPdfPlan['map_resolutions'][0]['remote_item_id']===1001
        && $mapPdfPlan['map_resolutions'][0]['remote_file_id']===25
        && $mapPdfPlan['map_resolutions'][0]['media_id']===5445
        && $mapPdfFeatures[0]['properties']['title']==='Marker 1'
        && $mapPdfFeatures[0]['geometry']['coordinates']===[-120,40]
        && str_contains($mapPdfFeatures[0]['properties']['caption'],'Marker caption 1')
        && str_contains($mapPdfList,'Open verified local document')
        && str_contains($mapPdfList,'https://local.example/files/original/map-document.pdf')
        && $mapPdfMediaBlocks[0]['o:attachment'][0]['o:item']['o:id']===5001
        && $mapPdfMediaBlocks[0]['o:attachment'][0]['o:media']['o:id']===5445
        && !str_contains(json_encode($mapPdfPlan),'d1234567890.cloudfront.net'),
    'PDF-backed map marker preserves its title, coordinates, local item/media link and verified local document URL without retaining CDN URLs'
);

$imageRoot=tempnam(sys_get_temp_dir(),'eei-prod-image-');
if ($imageRoot===false || !unlink($imageRoot) || !mkdir($imageRoot) || !mkdir($imageRoot.'/original')) throw new RuntimeException('Cannot create isolated production-image checksum fixture.');
$productionImageBytes='PNG fixture bytes';
$imageFilename='UN Convention.png';
if (file_put_contents($imageRoot.'/original/4c6e9701accc449.png',$productionImageBytes)!==strlen($productionImageBytes)) throw new RuntimeException('Cannot create production-image checksum fixture.');
$imageItem=new MultimediaItem(4164);
$imageMedia=new ChecksumFixtureMedia(4168,$imageFilename,$imageItem,'image/png');
$imageMedia->fileName='4c6e9701accc449.png'; $imageMedia->hash=hash('sha256',$productionImageBytes); $imageMedia->length=strlen($productionImageBytes);
$imageItem->setMedia([$imageMedia]);
$imageDb=new ObjectFixtureDatabase();
$imageDb->pdfMappingsById=[4164=>[['remote_id'=>39]]];
$imageDb->itemMappingsById=[39=>[['item_id'=>4164]]];
$imageDb->candidateOwners[39]=[['item_id'=>4164]];
$imageApi=new ObjectFixtureApi();
$imageApi->items[4164]=$imageItem;
$imageController=new MultimediaController($imageDb,$imageApi);
$imageController->records=[[
    'id'=>30,'item'=>['id'=>39],'mime_type'=>'image/png','original_filename'=>$imageFilename,
    'stored'=>true,'size'=>strlen($productionImageBytes),'authentication'=>hash('md5',$productionImageBytes),
    'file_urls'=>[
        'thumbnail'=>'https://d1234567890.cloudfront.net/4c6e9701/UN_Convention_derivative.jpg',
        'original'=>'https://d1234567890.cloudfront.net/4c6e9701/original/UN_Convention.png'
    ]
]];
$imageController->html='<h1>Defining Genocide</h1><div id="exhibit-blocks"><div class="exhibit-block layout-file-text"><div class="exhibit-items left fullsize captions-center"><a class="download-file" href="/exhibits/show/genocide/item/39"><img class="full" src="https://d1234567890.cloudfront.net/4c6e9701/UN_Convention_derivative.jpg" alt="UN Convention"></a><div class="exhibit-item-caption">Convention text.</div></div><p>Archival narrative.</p></div></div>';
(new ReflectionProperty(IndexController::class,'fileStore'))->setValue($imageController,new \Omeka\File\Store\Local($imageRoot));
[$directImagePreview,$directImagePlan]=multimediaPlan($imageController);
$directImageMedia=array_values(array_filter($directImagePlan['blocks'],fn($block)=>$block['o:layout']==='media'));
multimediaCheck(count($directImagePreview['blocks'][0]['attachments'])===1 && $directImagePreview['blocks'][0]['attachments'][0]['id']===39,'direct download-file image anchors are recognized as archival attachments');
multimediaCheck($directImageMedia[0]['o:attachment'][0]['o:item']['o:id']===4164 && $directImageMedia[0]['o:attachment'][0]['o:media']['o:id']===4168,'direct image resolves through original PNG provenance rather than the JPEG derivative');
multimediaCheck(str_contains($directImagePlan['media_resolutions'][0]['method'],'MD5') && str_contains($directImagePlan['media_resolutions'][0]['method'],'SHA-256'),'direct filename-backed image resolution reports checksum evidence');

$archivalFilenames=[
    'Robe à la Française Date: ca. 1770  Culture: French  Medium: silk, wool & metal (#1).png',
    'ca. 1805 Culture:French Medium:cotton, wool, metal.png',
];
foreach ($archivalFilenames as $index=>$archivalFilename) {
    $bytes='verified archival PNG '.$index;
    $thumbnail='https://example.omeka.net/files/thumbnails/archival-'.$index.'.jpg';
    $original='https://example.omeka.net/files/original/'.rawurlencode($archivalFilename);
    $record=checksumImageRecord(810+$index,$archivalFilename,$bytes,$thumbnail,$original);
    [$archivalController,$archivalRoot]=checksumImageController(
        [$record],
        [['id'=>820+$index,'source'=>$archivalFilename,'mime'=>'image/png','alt'=>'Archival garment']],
        $bytes
    );
    [, $archivalPlan]=multimediaPlan($archivalController);
    multimediaCheck($archivalPlan['media_resolutions'][0]['media_id']===820+$index,'Unicode, punctuation, and colon filenames checksum-verify as archival PNG originals');
    multimediaCheck(str_contains($archivalPlan['media_resolutions'][0]['method'],'SHA-256'),'JPEG thumbnail derivatives do not replace verified PNG original identity');
    cleanupChecksumImageRoot($archivalRoot);
}

foreach (['../unsafe.png','..\\unsafe.png','https://evil.example/unsafe.png',"unsafe\n.png"] as $unsafeFilename) {
    $bytes='unsafe filename image';
    $record=checksumImageRecord(830,$unsafeFilename,$bytes,'https://example.omeka.net/files/thumbnails/unsafe.jpg','https://example.omeka.net/files/original/actual.png');
    [$unsafeController,$unsafeRoot]=checksumImageController(
        [$record],
        [['id'=>831,'source'=>$unsafeFilename,'mime'=>'image/png']],
        $bytes
    );
    multimediaFailure(fn()=>multimediaPlan($unsafeController),'missing','path-like or URL original_filename metadata is never used as a trusted path or URL');
    cleanupChecksumImageRoot($unsafeRoot);
}

$wrongChecksumBytes='different local PNG bytes';
$expectedChecksumBytes='Classic source PNG bytes';
$wrongChecksumRecord=checksumImageRecord(
    840,'shared-archive.png',$expectedChecksumBytes,'https://example.omeka.net/files/thumbnails/shared.jpg',
    'https://example.omeka.net/files/original/shared-archive.png'
);
[$wrongChecksumImageController,$wrongChecksumImageRoot]=checksumImageController(
    [$wrongChecksumRecord],
    [['id'=>841,'source'=>'shared-archive.png','mime'=>'image/png']],
    $wrongChecksumBytes
);
multimediaFailure(fn()=>multimediaPlan($wrongChecksumImageController),'missing','identical filenames with different bytes fail Classic MD5 and local SHA-256 verification');
cleanupChecksumImageRoot($wrongChecksumImageRoot);

$duplicateBytes='identical cothurns archival bytes';
$duplicateRecords=[
    checksumImageRecord(154,'cothurns.jpg',$duplicateBytes,'https://example.omeka.net/files/thumbnails/cothurns-154.jpg','https://example.omeka.net/files/original/154/cothurns.jpg','image/jpeg'),
    checksumImageRecord(178,'cothurns.jpg',$duplicateBytes,'https://example.omeka.net/files/thumbnails/cothurns-178.jpg','https://example.omeka.net/files/original/178/cothurns.jpg','image/jpeg'),
];
$duplicateMediaSpecs=[
    ['id'=>1781,'source'=>'cothurns.jpg','mime'=>'image/jpeg','alt'=>'Cothurns'],
    ['id'=>1795,'source'=>'cothurns.jpg','mime'=>'image/jpeg','alt'=>'Cothurns'],
];
[$duplicateController,$duplicateRoot,$duplicateDatabase,$duplicateApi,$duplicateItem]=checksumImageController($duplicateRecords,$duplicateMediaSpecs,$duplicateBytes,['First cothurns caption.','Second cothurns caption.']);
try {
    multimediaPlan($duplicateController);
    throw new RuntimeException('FAIL: equivalent media were selected without administrator input');
} catch (MediaResolutionException $e) {
    multimediaCheck($e->status==='ambiguous' && $e->remoteFileId===154,'distinct Classic file IDs remain distinct until the attachment-specific candidate is explicitly selected');
    multimediaCheck(array_column($e->equivalentMediaCandidates,'media_id')===[1781,1795],'preflight identifies every checksum-verified equivalent local media candidate');
    multimediaCheck(count(array_unique(array_column($e->equivalentMediaCandidates,'sha256')))==1,'equivalent candidates expose independently verified, matching SHA-256 values');
}
[$duplicatePreview,$duplicatePlan]=multimediaPlan($duplicateController,null,[0=>1781,1=>1795]);
$duplicateMediaBlocks=array_values(array_filter($duplicatePlan['blocks'],fn($block)=>$block['o:layout']==='media'));
multimediaCheck($duplicatePlan['requires_equivalent_media_review'],'explicit equivalent selections require confirmation before creation');
multimediaCheck(array_column($duplicateMediaBlocks[0]['o:attachment'],'o:media')===[['o:id'=>1781],['o:id'=>1795]],'separate Classic file identities preserve their selected local media and source attachment order');
multimediaCheck(array_map('strip_tags',array_column($duplicateMediaBlocks[0]['o:attachment'],'o:caption'))===['First cothurns caption.','Second cothurns caption.'],'equivalent selection preserves each source caption in order');
multimediaCheck(array_column($duplicatePlan['media_resolutions'],'remote_file_id')===[154,178],'preflight diagnostics retain both distinct Classic file IDs');
multimediaCheck(str_contains($duplicatePlan['media_resolutions'][0]['method'],'Administrator-confirmed'),'selected equivalence is identified in preflight diagnostics');

$equivalentActionApi=new BatchActionApi($duplicateItem);
$equivalentAction=new BatchActionController($duplicateDatabase,$equivalentActionApi,null,new \Omeka\File\Store\Local($duplicateRoot));
$equivalentRootPath='/exhibits/show/synthetic';
$equivalentChildPath=$equivalentRootPath.'/clothing';
$equivalentAction->pages=[
    $equivalentRootPath=>'<h1>Synthetic exhibit</h1><div id="content"><p>Introduction.</p><a href="'.$equivalentChildPath.'">Clothing</a></div>',
    $equivalentChildPath=>$duplicateController->html,
];
$equivalentAction->records=$duplicateRecords;
$equivalentAction->input=new BatchActionParams();
$equivalentAction->input->query=['source'=>'https://example.omeka.net','exhibit'=>$equivalentRootPath,'mode'=>'batch','site_id'=>1];
$equivalentReview=$equivalentAction->indexAction()->data;
multimediaCheck($equivalentReview['batch']['blocked'] && $equivalentReview['batch']['rows'][1]['equivalent_media_candidates'],'batch preflight exposes safe equivalent candidates before any page creation');
$equivalentChoiceKey=hash('sha256',$equivalentChildPath);
$equivalentAction->input->query['equivalent_media_choices']=[$equivalentChoiceKey=>[0=>1781,1=>1795]];
$equivalentReview=$equivalentAction->indexAction()->data;
multimediaCheck(!$equivalentReview['batch']['blocked'] && $equivalentReview['batch']['requires_equivalent_media_review'],'batch preflight accepts explicit candidate selections but still requires administrator confirmation');
$equivalentReviewHtml=(new BatchViewRenderer())->render($equivalentReview);
multimediaCheck(str_contains($equivalentReviewHtml,'MD5') && str_contains($equivalentReviewHtml,'SHA-256'),'preflight displays verified candidate checksums for review');
$equivalentAction->isPost=true;
$equivalentAction->input->query['mode']='batch-create';
$equivalentAction->input->post=[
    'site_id'=>1,'token'=>$equivalentReview['token'],'confirm'=>'yes',
    'fingerprint'=>$equivalentReview['batch']['fingerprint'],
    'equivalent_media_choices'=>[$equivalentChoiceKey=>[0=>1781,1=>1795]],
];
$unconfirmedEquivalent=$equivalentAction->indexAction()->data;
multimediaCheck(str_contains($unconfirmedEquivalent['error'],'Explicitly confirm every checksum-verified equivalent media selection') && !$equivalentActionApi->created,'creation is blocked until equivalent selections are explicitly confirmed');
$equivalentAction->input->post['review_equivalent_media']='yes';
$confirmedEquivalent=$equivalentAction->indexAction()->data;
multimediaCheck(!$confirmedEquivalent['error'] && count($equivalentActionApi->created)===2,'creation revalidates the confirmed equivalent selections before creating exhibition pages');
cleanupChecksumImageRoot($duplicateRoot);

foreach (['alt','visibility'] as $conflict) {
    $conflictingSpecs=$duplicateMediaSpecs;
    if ($conflict==='alt') $conflictingSpecs[1]['alt']='Different description';
    else $conflictingSpecs[1]['public']=false;
    [$conflictingController,$conflictingRoot]=checksumImageController([$duplicateRecords[0]],$conflictingSpecs,$duplicateBytes);
    try {
        multimediaPlan($conflictingController,null,[0=>1795]);
        throw new RuntimeException('FAIL: conflicting equivalent media metadata was accepted');
    } catch (MediaResolutionException $e) {
        multimediaCheck($e->status==='ambiguous' && !$e->equivalentMediaCandidates,'conflicting accessibility or visibility metadata remains blocked without a selectable equivalent');
    }
    cleanupChecksumImageRoot($conflictingRoot);
}

foreach (['parent mapping','reverse ownership'] as $conflict) {
    [$conflictingProvenanceController,$conflictingProvenanceRoot,$conflictingProvenanceDatabase,,$conflictingProvenanceItem]=checksumImageController(
        [$duplicateRecords[0]],$duplicateMediaSpecs,$duplicateBytes
    );
    if ($conflict==='parent mapping') {
        $conflictingProvenanceDatabase->candidateMappings[700]=[['remote_id'=>42],['remote_id'=>43]];
    } else {
        $conflictingProvenanceDatabase->candidateOwners[42]=[['item_id'=>700],['item_id'=>701]];
    }
    try {
        (new ReflectionMethod(IndexController::class,'verifiedEquivalentMediaCandidates'))->invoke(
            $conflictingProvenanceController,'example.omeka.net',42,$conflictingProvenanceItem,
            $conflictingProvenanceItem->media(),[$duplicateRecords[0]],$duplicateRecords[0],'synthetic-identity',
            $conflictingProvenanceItem->media()
        );
        throw new RuntimeException('FAIL: conflicting equivalent media provenance was accepted');
    } catch (RuntimeException $e) {
        multimediaCheck(!str_contains($e->getMessage(),'FAIL:'),'conflicting '.$conflict.' remains blocked');
    }
    cleanupChecksumImageRoot($conflictingProvenanceRoot);
}

$overLimitMediaSpecs=[];
for ($index=0;$index<9;++$index) {
    $overLimitMediaSpecs[]=['id'=>1800+$index,'source'=>'cothurns.jpg','mime'=>'image/jpeg','alt'=>'Cothurns'];
}
[$overLimitController,$overLimitRoot]=checksumImageController([$duplicateRecords[0]],$overLimitMediaSpecs,$duplicateBytes);
try {
    multimediaPlan($overLimitController,null,[0=>1800]);
    throw new RuntimeException('FAIL: over-budget equivalent media candidates were accepted');
} catch (MediaResolutionException $e) {
    multimediaCheck($e->status==='ambiguous' && !$e->equivalentMediaCandidates,'equivalent media candidate limit remains enforced');
}
cleanupChecksumImageRoot($overLimitRoot);

$exactIdentityRecord=checksumImageRecord(
    850,'cothurns.jpg',$duplicateBytes,'https://example.omeka.net/files/thumbnails/exact.jpg',
    'https://example.omeka.net/files/original/cothurns.jpg','image/jpeg'
);
[$exactIdentityController,$exactIdentityRoot]=checksumImageController(
    [$exactIdentityRecord],
    [
        ['id'=>851,'source'=>'https://example.omeka.net/files/original/cothurns.jpg','mime'=>'image/jpeg'],
        ['id'=>852,'source'=>'cothurns.jpg','mime'=>'image/jpeg'],
    ],
    $duplicateBytes
);
[, $exactIdentityPlan]=multimediaPlan($exactIdentityController);
multimediaCheck($exactIdentityPlan['media_resolutions'][0]['media_id']===851,'one exact Classic original-URL identity takes precedence over filename-equivalent candidates');
cleanupChecksumImageRoot($exactIdentityRoot);

$paginatedBytes='PNG on Classic Files API page two';
$paginatedRecord=checksumImageRecord(
    860,'page-two.png',$paginatedBytes,'https://example.omeka.net/files/thumbnails/page-two.jpg',
    'https://example.omeka.net/files/original/page-two.png'
);
[$paginatedImageController,$paginatedImageRoot]=checksumImageController(
    [$paginatedRecord],
    [['id'=>861,'source'=>'page-two.png','mime'=>'image/png']],
    $paginatedBytes
);
$firstFilePage=[];
for ($i=0;$i<50;++$i) $firstFilePage[]=['id'=>900+$i,'item'=>['id'=>42],'file_urls'=>['thumbnail'=>'https://example.omeka.net/files/thumbs/decoy-'.$i.'.jpg']];
$paginatedImageController->recordsByPage=[1=>$firstFilePage,2=>[$paginatedRecord]];
[, $paginatedImagePlan]=multimediaPlan($paginatedImageController);
multimediaCheck($paginatedImagePlan['media_resolutions'][0]['media_id']===861 && count($paginatedImageController->queries)===2,'checksum resolution paginates all Classic file records before deciding a filename is missing');
cleanupChecksumImageRoot($paginatedImageRoot);

$mixedPdfImageController=$mixedController;
$mixedPdfImageController->html=str_replace('layout-file','layout-file-text',$mixedController->html);
[$mixedPdfImagePreview,$mixedPdfImagePlan]=multimediaPlan($mixedPdfImageController);
multimediaCheck(array_column($mixedPdfImagePreview['blocks'][0]['attachments'],'type')===['pdf','image'],'layout-file-text mixed PDF and image attachments remain in source type order');
multimediaCheck(array_column($mixedPdfImagePlan['media_resolutions'],'media_id')===[1902,1901],'layout-file-text mixed PDF and image media preserve source attachment order');

$badPdfChecksumController=new MultimediaController($pdfDb,$pdfApi);
$badPdfChecksumController->records=$pdfController->records;
$badPdfChecksumController->records[0]['authentication']='00000000000000000000000000000000';
$badPdfChecksumController->html=$pdfController->html;
(new ReflectionProperty(IndexController::class,'fileStore'))->setValue($badPdfChecksumController,new \Omeka\File\Store\Local($pdfRoot));
try {
    multimediaPlan($badPdfChecksumController);
    throw new RuntimeException('FAIL: mismatched PDF MD5 was accepted');
} catch (MediaResolutionException $e) {
    multimediaCheck($e->status==='missing','PDF filename-only resolution blocks on a mismatched legacy MD5');
}

$badImageChecksumController=new MultimediaController($imageDb,$imageApi);
$badImageChecksumController->records=$imageController->records;
$badImageChecksumController->records[0]['authentication']='00000000000000000000000000000000';
$badImageChecksumController->html=$imageController->html;
(new ReflectionProperty(IndexController::class,'fileStore'))->setValue($badImageChecksumController,new \Omeka\File\Store\Local($imageRoot));
try {
    multimediaPlan($badImageChecksumController);
    throw new RuntimeException('FAIL: mismatched PNG MD5 was accepted');
} catch (RuntimeException $e) {
    multimediaCheck(str_contains($e->getMessage(),'checksum') || str_contains($e->getMessage(),'Missing image media'),'direct image filename-only resolution blocks on mismatched checksum metadata');
}

$privatePdfController=new MultimediaController($pdfDb,$pdfApi);
$privatePdfController->records=[];
$privatePdfController->html=$pdfController->html;
(new ReflectionProperty(IndexController::class,'fileStore'))->setValue($privatePdfController,new \Omeka\File\Store\Local($pdfRoot));
try {
    multimediaPlan($privatePdfController);
    throw new RuntimeException('FAIL: inaccessible private PDF was accepted');
} catch (MediaResolutionException $e) {
    multimediaCheck($e->status==='missing','inaccessible source PDF metadata is reported as missing rather than exposed');
}

echo "Multimedia attachment tests passed\n";
}
