<?php
namespace Laminas\Mvc\Controller { class AbstractActionController {} }
namespace Laminas\View\Model { class ViewModel {} }
namespace Laminas\Session { class Container {
    public static $values=[];
    public function __get($key) { return self::$values[$key]??null; }
    public function __set($key,$value) { self::$values[$key]=$value; }
} }
namespace Omeka\File\Store { class Local {
    private $path;
    public function __construct($path) { $this->path=$path; }
    public function getLocalPath($path) { return $this->path.'/'.$path; }
} }
namespace {
require_once __DIR__.'/../src/Controller/IndexController.php';

use ExpressExhibitImporter\Controller\IndexController;

function nwCheck($condition,$message) {
    if (!$condition) throw new RuntimeException('FAIL: '.$message);
}
class NwDb {
    public $mediaRows=[],$mappings=[],$owners=[];
    public function fetchAllAssociative($sql,$params) {
        if(str_contains($sql,'FROM media m')) return $this->mediaRows;
        if(str_contains($sql,'r.item_id = ?')) return $this->mappings[$params[0]]??[];
        if(str_contains($sql,'AND r.remote_id = ?')) return $this->owners[$params[3]]??[];
        if(str_contains($sql,'INNER JOIN item i ON i.id = r.item_id')) return $this->owners[$params[3]]??[];
        return [];
    }
    public function fetchOne($sql,$params) { return false; }
}
class NwApi {
    public $items=[];
    public function read($type,$id){
        if(!isset($this->items[$id])) throw new RuntimeException('Unexpected API read');
        return new class($this->items[$id]) { private $item; public function __construct($item){$this->item=$item;} public function getContent(){return $this->item;} };
    }
}
class NwController extends IndexController {
    public $html;
    public $records=[];
    protected function document($host,$path,&$resolvedPath=null) {
        $resolvedPath=$path;
        $doc=new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8">'.$this->html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
        return $doc;
    }
    protected function fileApiPage($host,$path) { return $this->records; }
}
function nwPreview($fixture) {
    $controller=new NwController(new NwDb(),new NwApi());
    $controller->html=file_get_contents(__DIR__.'/fixtures/'.$fixture);
    $preview=(new ReflectionMethod(IndexController::class,'preview'))->invoke(
        $controller,'example.omeka.net','/exhibits/show/synthetic/page','https://example.omeka.net'
    );
    return [$controller,$preview];
}

class NwMedia {
    private $id,$source,$owner,$mime,$size,$sha;
    public function __construct($id,$source,$owner,$mime,$size=37977408,$sha=null) { $this->id=$id;$this->source=$source;$this->owner=$owner;$this->mime=$mime;$this->size=$size;$this->sha=$sha; }
    public function id(){return $this->id;}
    public function source(){return $this->source;}
    public function item(){return $this->owner;}
    public function mediaType(){return $this->mime;}
    public function size(){return $this->size;}
    public function sha256(){return $this->sha;}
}
class NwItem {
    private $id,$media=[];
    public function __construct($id){$this->id=$id;}
    public function id(){return $this->id;}
    public function media(){return $this->media;}
    public function setMedia($media){$this->media=$media;}
}

[$nestedController,$nestedPreview]=nwPreview('nw-nested-captions.html');
$attachments=$nestedPreview['blocks'][0]['attachments'];
nwCheck(count($attachments)===2,'nested sibling fixture retains two image attachments');
nwCheck(str_contains($attachments[0]['caption'],'Original item 69 historical context.'),'nested item 69 caption uses the leaf caption container');
nwCheck(str_contains($attachments[1]['caption'],'Original item 58 survivor context.'),'nested item 58 caption uses the leaf nested container');

[$madleyController,$madleyPreview]=nwPreview('nw-madley-audio.html');
nwCheck(count($madleyPreview['blocks'][0]['attachments'])===1,'Madley MP3 is extracted as a native audio attachment');
nwCheck($madleyPreview['blocks'][0]['attachments'][0]['type']==='audio','Madley MP3 attachment type is audio');
nwCheck($madleyPreview['blocks'][0]['attachments'][0]['fallback_filename']==='Madley_Tolowa.mp3','Madley MP3 fallback filename is retained');
nwCheck(str_contains($madleyPreview['blocks'][0]['attachments'][0]['caption'],'Benjamin Madley'),'Madley MP3 sibling caption is associated');

$audioDb=new NwDb();
$audioDb->mediaRows=[['media_id'=>4151,'item_id'=>4147,'source'=>'Madley_Tolowa.mp3','media_type'=>'audio/mpeg']];
$audioDb->mappings=[4147=>[['remote_id'=>29]]];
$audioDb->owners=[29=>[['item_id'=>4147]]];
$audioItem=new NwItem(4147);
$audioMedia=new NwMedia(4151,'Madley_Tolowa.mp3',$audioItem,'audio/mpeg',37977408);
$audioItem->setMedia([$audioMedia]);
$audioApi=new NwApi();
$audioApi->items[4147]=$audioItem;
$audioController=new NwController($audioDb,$audioApi);
$signedMadley='https://d1y502jg6fpugt.cloudfront.net/27281/archive/files/c0b16ab1f2c2b6fc816e5fc2f12c0503.mp3?X-Amz-Algorithm=SYNTHETIC&X-Amz-Credential=SYNTHETIC&X-Amz-Signature=SYNTHETIC';
$audioController->records=[[
    'id'=>23,'item'=>['id'=>29],'mime_type'=>'audio/mpeg','original_filename'=>'Madley_Tolowa.mp3','size'=>37977408,
    'file_urls'=>['original'=>$signedMadley],
]];
$audioResolution=(new ReflectionMethod(IndexController::class,'resolveAudioBySource'))->invoke($audioController,'rnp.omeka.net',$signedMadley,'https://rnp.omeka.net','Madley_Tolowa.mp3');
nwCheck((int)$audioResolution['media']->id()===4151,'live signed CloudFront MP3 resolves by exact Classic file identity, ownership and size');
$audioController->html=file_get_contents(__DIR__.'/fixtures/nw-madley-audio.html');
$audioPreview=(new ReflectionMethod(IndexController::class,'preview'))->invoke($audioController,'example.omeka.net','/exhibits/show/synthetic/madley','https://example.omeka.net');
$audioPlan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($audioController,$audioPreview);
$audioMediaBlocks=array_values(array_filter($audioPlan['blocks'],fn($block)=>$block['o:layout']==='media'));
nwCheck(
    $audioMediaBlocks[0]['o:attachment'][0]['o:item']['o:id']===4147
        && $audioMediaBlocks[0]['o:attachment'][0]['o:media']['o:id']===4151
        && !str_contains(json_encode($audioPlan),'d1y502jg6fpugt.cloudfront.net')
        && !str_contains(json_encode($audioPlan),'SYNTHETIC'),
    'audio plan uses the selected local media and caption without persisting an expiring source CDN URL'
);

[$emptyController,$emptyPreview]=nwPreview('nw-empty-definition.html');
nwCheck($emptyPreview['empty_source'],'sanitized definition fixture is detected as structurally empty');
$emptyPlan=(new ReflectionMethod(IndexController::class,'plan'))->invoke($emptyController,$emptyPreview);
nwCheck($emptyPlan['requires_empty_page_review'],'genuinely empty source page still has a separate title-only approval gate');

$describePdfViewer=new ReflectionMethod(IndexController::class,'describePdfViewer');
$viewerUrl='https://example.omeka.net/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file=https%3A%2F%2Fexample.invalid%2Farchive%2Ffiles%2Ftarget.pdf';
$viewer=$describePdfViewer->invoke(null,$viewerUrl,'example.omeka.net','https://example.omeka.net/exhibits/show/synthetic/page');
nwCheck($viewer['valid'],'encoded PDF iframe file parameter resolves to an exact HTTPS PDF identity');
nwCheck($viewer['source_identity']==='https://example.invalid/archive/files/target.pdf','encoded PDF identity uses the decoded stored file URL');

$renamed=$describePdfViewer->invoke(null,$viewerUrl,'example.omeka.net','https://example.omeka.net/exhibits/show/synthetic/page');
nwCheck($renamed['valid'],'PDF viewer regression remains independent of filename-only matching');

$signedPdf='https://d1234567890.cloudfront.net/1fad4beedfaf9a434b74096132f52b22.pdf?X-Amz-Algorithm=SYNTHETIC&X-Amz-Credential=SYNTHETIC&X-Amz-Signature=SYNTHETIC';
$signedViewer='https://example.omeka.net/plugins/PdfEmbed/views/shared/pdf-embed-js/web/viewer.html?file='.rawurlencode($signedPdf);
$signedPdfDescription=$describePdfViewer->invoke(null,$signedViewer,'example.omeka.net','https://example.omeka.net/exhibits/show/synthetic/page');
nwCheck($signedPdfDescription['valid'],'signed CloudFront PdfEmbed file parameter remains a validated nested PDF identity');
nwCheck(strpos((string)$signedPdfDescription['source_identity'],'SYNTHETIC')===false,'signed PdfEmbed credentials are excluded from the normalized PDF identity');

echo "NW Genocide compatibility fixtures passed\n";
}
