<?php
use WaldorfshopTranslations\Core\TranslationEngine;
use WaldorfshopTranslations\Services\Gateway;

class ProductFieldHttp extends ConfigurationHttpFixture
{
    public $bulletValues = [];
    public $imageNames = [];
    public $writes = [];
    public $loseFirstResponse = false;

    public function __construct()
    {
        parent::__construct(configValues());
        foreach ([26=>'exklusive Kooperation mit Waldorfkind', 27=>'vier unterschiedliche Weihnachtsmotive', 28=>'passend für Lampe und Rahmen'] as $property=>$value) {
            $relation = 100 + $property;
            $this->bulletValues[$relation]['de'] = ['relationId'=>$relation,'id'=>1000+$property,'lang'=>'de','value'=>$value];
        }
        $this->bulletValues[126]['en'] = ['relationId'=>126,'id'=>2026,'lang'=>'en','value'=>'Exclusive Waldorfkind collaboration'];
        $this->bulletValues[127]['en'] = ['relationId'=>127,'id'=>2027,'lang'=>'en','value'=>'vier unterschiedliche Weihnachtsmotive'];
        $this->imageNames[77]['de'] = ['imageId'=>77,'lang'=>'de','alternate'=>'Vier weihnachtliche Silhouetten','name'=>'German image title'];
        $this->imageNames[77]['en'] = ['imageId'=>77,'lang'=>'en','alternate'=>'','name'=>'Image title'];
        $this->imageNames[78]['de'] = ['imageId'=>78,'lang'=>'de','alternate'=>''];
    }

    public function request(string $service, string $method, string $path, array $body=[], array $query=[])
    {
        if ($method === 'GET') {
            if ($path === '/rest/items/42/variations/420/descriptions') {
                return [['itemId'=>42,'lang'=>'de','name'=>'Set'],['itemId'=>42,'lang'=>'en','name'=>'Set']];
            }
            if ($path === '/rest/items/42/variations') { return [['itemId'=>42,'id'=>420],['itemId'=>42,'id'=>421]]; }
            if ($path === '/rest/v2/properties/relations') {
                expect($query['type'] === 'item' && $query['with'] === 'values');
                if ($query['targetId'] === 421) { return []; }
                $rows = [];
                foreach ($this->bulletValues as $relation=>$values) {
                    $rows[] = ['targetId'=>420,'type'=>'item','groupId'=>8,'propertyId'=>$relation-100,'id'=>$relation,'values'=>array_values($values)];
                }
                $rows[] = ['targetId'=>420,'type'=>'item','groupId'=>8,'propertyId'=>29];
                return $rows;
            }
            if ($path === '/rest/items/42/images') { return [['itemId'=>42,'id'=>77],['itemId'=>42,'id'=>78]]; }
            if (preg_match('~/images/(77|78)/names$~', $path, $matches)) { return array_values($this->imageNames[$matches[1]]); }
        }
        if ($method === 'POST' || $method === 'PUT') {
            $lang = $body['lang'];
            if (isset($body['relationId'])) {
                throw new RuntimeException('Property values must use the official SDK repository.');
            } elseif (isset($body['imageId'])) {
                throw new RuntimeException('Image names must use the official SDK repository.');
            } else { throw new RuntimeException('Unexpected article write'); }
            $this->writes[] = [$path,$body];
            if ($this->loseFirstResponse) { $this->loseFirstResponse=false; throw new RuntimeException('Lost write response'); }
            return [];
        }
        throw new RuntimeException('Unexpected fixture route: ' . $path);
    }
}

class ProductFieldPropertyValues
{
    private $http;
    public $calls = [];
    public function __construct(ProductFieldHttp $http) { $this->http = $http; }
    public function create(array $body)
    {
        $old = $this->http->bulletValues[$body['relationId']][$body['lang']] ?? null;
        expect($old === null, 'Existing property locale must be updated.');
        return $this->save('create', 3000+$body['relationId'], $body);
    }
    public function update(int $id, array $body)
    {
        $old = $this->http->bulletValues[$body['relationId']][$body['lang']] ?? null;
        expect($old !== null && $old['id'] === $id, 'Update must use the owned locale ID.');
        return $this->save('update', $id, $body);
    }
    private function save(string $method, int $id, array $body)
    {
        $this->calls[] = [$method,$id,$body];
        $this->http->bulletValues[$body['relationId']][$body['lang']] = $body + ['id'=>$id];
        $this->http->writes[] = ['sdk:' . $method . ':' . $id,$body];
        if ($this->http->loseFirstResponse) { $this->http->loseFirstResponse=false; throw new RuntimeException('Lost SDK write response'); }
        return $body + ['id'=>$id];
    }
}

class ProductFieldImageNames
{
    private $http;
    public function __construct(ProductFieldHttp $http) { $this->http = $http; }
    public function create(array $body)
    {
        expect(!isset($this->http->imageNames[$body['imageId']][$body['lang']]));
        expect(is_string($body['name'] ?? null) && trim($body['name']) !== '', 'New image locale requires a name.');
        return $this->save('create', $body);
    }
    public function update(array $body, int $imageId, string $lang)
    {
        expect($body['imageId'] === $imageId && $body['lang'] === $lang);
        expect(isset($this->http->imageNames[$imageId][$lang]) && !array_key_exists('name', $body));
        return $this->save('update', $body);
    }
    private function save(string $method, array $body)
    {
        $old = $this->http->imageNames[$body['imageId']][$body['lang']] ?? [];
        $this->http->imageNames[$body['imageId']][$body['lang']] = $body + $old;
        $this->http->writes[] = ['sdk:image:' . $method,$body];
        return $body + $old;
    }
}

class ProductFieldGateway extends Gateway
{
    public $calls = 0;
    public function verifyGlossary(): void {}
    public function checkTranslationBudget(string $source): void {}
    public function translateWithUsage(string $source, array $options): array
    {
        $this->calls++;
        return ['text'=>'EN ' . $source,'billed_characters'=>null];
    }
    public function hasAnyTrigger(array $candidate): bool { return true; }
    public function addReviewTag(int $id): void {}
    public function removeTrigger(int $id): void {}
}

function productFieldTests(): array
{
    return [
        'new image locale falls back to the existing German article name'=>function () {
            $http = new ProductFieldHttp();
            unset($http->imageNames[77]['de']['name']);
            $gateway = new ProductFieldGateway($http, new ProductFieldPropertyValues($http), new ProductFieldImageNames($http));
            $candidate = ['item_id'=>42,'variation_id'=>420];
            $gateway->texts($candidate);
            $gateway->writeTexts($candidate,'fr',['imageAlt:77'=>'Quatre silhouettes'],false);
            expect($http->imageNames[77]['fr']['name'] === 'Set');
            expect($http->imageNames[77]['de']['alternate'] === 'Vier weihnachtliche Silhouetten');
        },
        'three shop properties and image alternate use language-specific rows and replay a partial save'=>function () {
            [$store,,,$candidate,$settings] = fixture();
            $settings['targets'] = ['en'=>'EN-GB'];
            $store->put('baseline:42',['en'=>['name'=>['source'=>'Set','target'=>'Set']]]);
            $http = new ProductFieldHttp();
            $gateway = new ProductFieldGateway($http, new ProductFieldPropertyValues($http), new ProductFieldImageNames($http));
            $engine = new TranslationEngine($store,$gateway,$settings);
            expect($engine->run($candidate,false)['status'] === 'prepared');
            expect($gateway->calls === 3 && !$http->writes);
            $http->loseFirstResponse = true;
            raises(function () use ($engine,$candidate) { $engine->run($candidate,true); });
            expect($engine->run($candidate,true)['status'] === 'complete');
            expect(count($http->writes) === 3 && $gateway->calls === 3);
            expect($http->bulletValues[126]['en']['value'] === 'Exclusive Waldorfkind collaboration');
            expect($http->bulletValues[127]['en']['value'] === 'EN vier unterschiedliche Weihnachtsmotive');
            expect($http->bulletValues[128]['en']['value'] === 'EN passend für Lampe und Rahmen');
            expect($http->imageNames[77]['en']['alternate'] === 'EN Vier weihnachtliche Silhouetten');
            expect($http->imageNames[77]['en']['name'] === 'Image title' && !isset($http->imageNames[78]['en']));
            expect($engine->run($candidate,true)['status'] === 'complete' && $gateway->calls === 3 && count($http->writes) === 3);
        },
        'new image locale retains the source image title and existing titles stay untouched'=>function () {
            $http = new ProductFieldHttp();
            $gateway = new ProductFieldGateway($http, new ProductFieldPropertyValues($http), new ProductFieldImageNames($http));
            $candidate = ['item_id'=>42,'variation_id'=>420];
            $gateway->texts($candidate);
            $gateway->writeTexts($candidate,'fr',['imageAlt:77'=>'Quatre silhouettes'],false);
            expect($http->imageNames[77]['fr'] === ['imageId'=>77,'lang'=>'fr','alternate'=>'Quatre silhouettes','name'=>'German image title']);
            raises(function () use ($gateway,$candidate) { $gateway->writeTexts($candidate,'de',['imageAlt:77'=>'bad'],true); });
            raises(function () use ($gateway,$candidate) { $gateway->writeTexts($candidate,'en',['imageAlt:999'=>'bad'],true); });
            raises(function () use ($gateway,$candidate) { $gateway->writeTexts($candidate,'en',['bullet:420:29:129'=>'bad'],true); });
            raises(function () use ($gateway,$candidate) { $gateway->writeTexts($candidate,'en',['bullet:421:28:128'=>'bad'],true); });
            expect(count($http->writes) === 1);
        }
    ];
}
