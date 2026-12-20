<?php
namespace Laminas\EventManager {
    interface EventManagerAwareInterface {}
    trait EventManagerAwareTrait {
        private $events;
        public function getEventManager() { return $this->events ??= new \TestEventManager(); }
    }
}
namespace Laminas\ServiceManager { interface ServiceLocatorInterface {} }
namespace Laminas\Form {
    class Fieldset {}
    class Form {
        public $fields=[];
        public function get($name) { return $this->fields[$name]; }
        public function setData($data) {}
    }
}
namespace Laminas\View\Renderer {
    class PhpRenderer {
        public function plugin($name) { return null; }
        public function escapeHtml($value) { return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
        public function partial($template,$vars) {
            extract($vars);
            ob_start();
            $root=$template==='common/block-layout/mapping-block' ? getenv('MAPPING_SOURCE_DIR').'/view' : getenv('OMEKA_SOURCE_DIR').'/application/view';
            include $root.'/'.$template.'.phtml';
            return ob_get_clean();
        }
        public function siteSetting($name) { return null; }
        public function url($route,$params=[],$reuse=false) { return '/mapping'; }
    }
}
namespace Omeka\Module { class Manager {
    const STATE_ACTIVE='active';
    public function getModule($name) { return false; }
} }
namespace Omeka\Stdlib { class ErrorStore {} }
namespace Omeka\Site\BlockLayout {
    abstract class AbstractBlockLayout {}
    interface TemplateableBlockLayoutInterface {}
}
namespace Omeka\Api\Adapter {
    interface FulltextSearchableInterface {}
    trait SiteSlugTrait {}
    class AbstractEntityAdapter {
        public $services;
        public function getAdapter($name) { return $this->services->itemAdapter; }
        public function getServiceLocator() { return $this->services; }
    }
}
namespace Omeka\Api\Representation {
    class AbstractRepresentation {
        protected $services;
        public function setServiceLocator($services) { $this->services=$services; }
    }
    class SitePageBlockRepresentation {
        private $block;
        public function __construct($block) { $this->block=$block; }
        public function dataValue($name,$default=null) { return $this->block->getData()[$name]??$default; }
        public function data() { return $this->block->getData(); }
        public function attachments() { return []; }
    }
}
namespace Omeka\Entity {
    class SitePageBlock {
        private $data;
        private $attachments;
        public function __construct($data=[]) { $this->data=$data; $this->attachments=new \TestCollection(); }
        public function getData() { return $this->data; }
        public function setData($data) { $this->data=$data; }
        public function getAttachments() { return $this->attachments; }
    }
    class SiteBlockAttachment {
        private $caption;
        public function setBlock($block) {}
        public function setItem($item) {}
        public function setMedia($media) {}
        public function setCaption($caption) { $this->caption=$caption; }
        public function setPosition($position) {}
        public function getCaption() { return $this->caption; }
    }
}
namespace {
class TestEventManager {
    public function prepareArgs($args) { return $args; }
    public function trigger($event,$target,$args) {}
}
class TestCollection implements \IteratorAggregate {
    public $values=[];
    public function toArray() { return $this->values; }
    public function add($value) { $this->values[]=$value; }
    public function remove($key) { unset($this->values[$key]); }
    public function getIterator(): \Traversable { return new \ArrayIterator($this->values); }
}
class TestServices implements \Laminas\ServiceManager\ServiceLocatorInterface {
    public $purifier;
    public $itemAdapter;
    public function __construct($purifier) {
        $this->purifier=$purifier;
        $this->itemAdapter=new class {
            public function findEntity($id) {
                return new class {
                    public function getMedia() {
                        return new class { public function get($id) { return null; } };
                    }
                };
            }
        };
    }
    public function get($name) {
        if ($name!=='Omeka\HtmlPurifier') throw new \RuntimeException('Unexpected service '.$name);
        return $this->purifier;
    }
}
class TestRenderedAttachment {
    private $representation;
    public function __construct($representation) { $this->representation=$representation; }
    public function item() { return new class { public function primaryMedia() { return null; } }; }
    public function media() { return null; }
    public function caption() { return $this->representation->caption(); }
}

$omeka=getenv('OMEKA_SOURCE_DIR');
$htmlPurifier=getenv('HTMLPURIFIER_SOURCE_DIR');
if (!$omeka || !$htmlPurifier) {
    echo "Omeka core integration tests skipped: set OMEKA_SOURCE_DIR and HTMLPURIFIER_SOURCE_DIR.\n";
    return;
}
require $htmlPurifier.'/library/HTMLPurifier.auto.php';
require $omeka.'/application/src/Stdlib/HtmlPurifier.php';
require $omeka.'/application/src/Site/BlockLayout/Html.php';
require $omeka.'/application/src/Api/Adapter/SitePageAdapter.php';
require $omeka.'/application/src/Api/Representation/SiteBlockAttachmentRepresentation.php';
require __DIR__.'/caption_content_test.php';

$purifier=new \Omeka\Stdlib\HtmlPurifier(true);
captionCheck(!str_contains($purifier->purify('<p id="eei-test">reference</p>'),'id='),'Omeka default purifier removes IDs');
[$controller,$preview]=captionPreview($fixture,$purifier);
$plan=captionPlan($controller,$preview);
$youtubeUrl='https://www.youtube.com/watch?v=video123&list=playlist456&t=42s';
$youtubeHtml=captionPage(imageAnchor().'<div class="slide-meta"><div class="exhibit-item-caption"><p><a href="'.$youtubeUrl.'">Watch the video</a></p></div></div>');
[$youtubeController,$youtubePreview]=captionPreview($youtubeHtml,$purifier);
$youtubePlan=captionPlan($youtubeController,$youtubePreview);
$youtubeCaption=$youtubePlan['blocks'][1]['o:attachment'][0]['o:caption'];
$purifiedYoutubeCaption=$purifier->purify($youtubeCaption);
$youtubeDoc=new \DOMDocument();
$youtubeDoc->loadHTML('<?xml encoding="UTF-8">'.$purifiedYoutubeCaption,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
$youtubeAnchor=(new \DOMXPath($youtubeDoc))->query('//a')->item(0);
captionCheck($youtubeAnchor && $youtubeAnchor->getAttribute('href')===$youtubeUrl,'Omeka HTML purifier preserves functional YouTube query parameters in captions');
$htmlBlocks=array_values(array_filter($plan['blocks'],fn($block)=>$block['o:layout']==='html'));
$mediaBlocks=array_values(array_filter($plan['blocks'],fn($block)=>$block['o:layout']==='media'));
$layout=new \Omeka\Site\BlockLayout\Html($purifier);
$entity=new \Omeka\Entity\SitePageBlock($htmlBlocks[0]['o:data']);
$layout->onHydrate($entity,new \Omeka\Stdlib\ErrorStore());
$renderer=new \Laminas\View\Renderer\PhpRenderer();
$rendered=$layout->render($renderer,new \Omeka\Api\Representation\SitePageBlockRepresentation($entity));
captionCheck(str_contains($rendered,'Footnote with <strong>emphasis</strong>'),'Omeka HTML block hydration and rendering retain reference content');
$services=new TestServices($purifier);
$adapter=new \Omeka\Api\Adapter\SitePageAdapter();
$adapter->services=$services;
$mediaEntity=new \Omeka\Entity\SitePageBlock();
$hydrate=new \ReflectionMethod($adapter,'hydrateAttachments');
captionCheck($hydrate->invoke($adapter,$mediaBlocks[0]['o:attachment'],$mediaEntity,new \Omeka\Stdlib\ErrorStore()),'Omeka page adapter hydrates attachments');
$representation=new \Omeka\Api\Representation\SiteBlockAttachmentRepresentation($mediaEntity->getAttachments()->values[0],$services);
$caption=$representation->caption();
captionCheck(str_contains($caption,'href="https://example.omeka.net/exhibits/show/synthetic/page#note-1"') && str_contains($caption,'reference on original page'),'Omeka attachment hydration and representation retain fallback links');
$mediaRendered=$renderer->partial('common/block-layout/file',[
    'classes'=>[],'attachments'=>[new TestRenderedAttachment($representation)],'mediaDisplay'=>'',
    'showTitleOption'=>'no_title',
]);
captionCheck(str_contains($mediaRendered,$caption),'Omeka media block template renders the hydrated caption');
$enabledPurifier=new \Omeka\Stdlib\HtmlPurifier(true);
$enabledPurifier->getConfig()->set('Attr.EnableID',true);
[$controller,$preview]=captionPreview($fixture,$enabledPurifier);
$enabledPlan=captionPlan($controller,$preview);
$enabledCaption=$enabledPlan['blocks'][1]['o:attachment'][0]['o:caption'];
captionCheck(str_contains($enabledCaption,'href="#eei-') && !str_contains($enabledCaption,'reference on original page'),'internal references remain local when the existing purifier permits IDs');
$markers=[
    ['title'=>'First & <site>','latitude'=>40.0,'longitude'=>-124.0,'caption'=>'<p>First &amp; second</p><p>Another paragraph</p>'],
    ['title'=>'Second','latitude'=>40.0,'longitude'=>-124.0,'caption'=>''],
    ['title'=>'Third','latitude'=>41.0,'longitude'=>-123.0,'caption'=>'<p>Third caption</p>'],
];
$locationHtml=(new \ReflectionMethod(\ExpressExhibitImporter\Controller\IndexController::class,'mapLocationList'))->invoke($controller,$markers,true);
$locationEntity=new \Omeka\Entity\SitePageBlock(['html'=>$locationHtml]);
$layout->onHydrate($locationEntity,new \Omeka\Stdlib\ErrorStore());
$locationRendered=$layout->render($renderer,new \Omeka\Api\Representation\SitePageBlockRepresentation($locationEntity));
$locationDoc=new \DOMDocument();
$locationDoc->loadHTML('<?xml encoding="UTF-8">'.$locationRendered,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
captionCheck($locationDoc->getElementsByTagName('li')->length===3 && str_contains($locationDoc->textContent,'First & <site>'),'Omeka purifier preserves the ordered accessible location list and escaped titles');
$mapBlock=(new \ReflectionMethod(\ExpressExhibitImporter\Controller\IndexController::class,'nativeMapBlock'))->invoke($controller,$markers);
$mapData=json_decode($mapBlock['o:data']['overlays'][0]['geojson'],true,16,JSON_THROW_ON_ERROR);
captionCheck($mapData['features'][0]['properties']['caption']==="First & second\nAnother paragraph" && $mapData['features'][0]['geometry']['coordinates']===[-124,40] && count($mapData['features'])===3,'GeoJSON preserves caption text, coordinate order and overlapping occurrences');
$mapping=getenv('MAPPING_SOURCE_DIR');
if ($mapping) {
    require $mapping.'/src/Form/Fieldset/DefaultViewFieldset.php';
    require $mapping.'/src/Form/Fieldset/OverlaysFieldset.php';
    require $mapping.'/src/Form/Fieldset/TimelineFieldset.php';
    require $mapping.'/src/Form/BlockLayoutMapForm.php';
    require $mapping.'/src/Site/BlockLayout/AbstractMap.php';
    require $mapping.'/src/Site/BlockLayout/Map.php';
    $form=new \Mapping\Form\BlockLayoutMapForm();
    $form->fields=[
        'default_view'=>new \Mapping\Form\Fieldset\DefaultViewFieldset(),
        'overlays'=>new \Mapping\Form\Fieldset\OverlaysFieldset(),
        'timeline'=>new \Mapping\Form\Fieldset\TimelineFieldset(),
    ];
    $formManager=new class($form) {
        private $form;
        public function __construct($form) { $this->form=$form; }
        public function get($name) { return $this->form; }
    };
    $mapLayout=new \Mapping\Site\BlockLayout\Map();
    $mapLayout->setFormElementManager($formManager);
    $mapLayout->setModuleManager(new \Omeka\Module\Manager());
    $mapEntity=new \Omeka\Entity\SitePageBlock($mapBlock['o:data']);
    $mapLayout->onHydrate($mapEntity,new \Omeka\Stdlib\ErrorStore());
    $renderedMap=$mapLayout->render($renderer,new \Omeka\Api\Representation\SitePageBlockRepresentation($mapEntity));
    $renderedDoc=new \DOMDocument();
    $renderedDoc->loadHTML($renderedMap,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
    $mapNode=(new \DOMXPath($renderedDoc))->query('//*[contains(concat(" ",normalize-space(@class)," ")," mapping-map ")]')->item(0);
    $renderedData=json_decode($mapNode->getAttribute('data-data'),true,32,JSON_THROW_ON_ERROR);
    captionCheck($renderedData['bounds']==='-124,40,-123,41' && $renderedData['overlays'][0]['open'] && json_decode($renderedData['overlays'][0]['geojson'],true,16,JSON_THROW_ON_ERROR)===$mapData,'Mapping 2.4.1 hydrates and renders the page-local GeoJSON overlay and bounds');
    captionCheck(json_decode($mapNode->getAttribute('data-items-query'),true,16,JSON_THROW_ON_ERROR)===['id'=>0],'native map block does not attach or query shared item features');
} else {
    echo "Mapping integration tests skipped: set MAPPING_SOURCE_DIR.\n";
}
echo "Omeka 4.1.1 core purifier integration tests passed (isolated service stubs; no database).\n";
}
