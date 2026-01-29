<?php

namespace Services;

use Lib\BitrixClient;

class ProductService
{
    private BitrixClient $bx;
    private LoggerService $log;
    private array $cfg;
    
    public function __construct(BitrixClient $bx, LoggerService $log, array $cfg)
    {
        $this->bx = $bx;
        $this->log = $log;
        $this->cfg = $cfg;
    }
    
    //получаем список товаров сделки
    public function getDealProducts(int $dealId): array
    {
        $rows = $this->bx->call('crm.deal.productrows.get', ['id' => $dealId]) ?? [];
        $this->log->info('Deal products', ['deal' => $dealId, 'count' => count($rows)]);
        
        /*$updateProduct = false;
        $product = new ProductService($this->bx, $this->log, $this->cfg);
        foreach ($rows as &$row) {
            if ( ! empty($row['PRODUCT_NAME']) && $row['PRODUCT_ID'] == 0) {
                $row['PRODUCT_ID'] = $product->getOrCreateCatalogProduct($row); die();
                if($row['PRODUCT_ID'] > 0){
                    $updateProduct = true;
                }
            }
        }
        if($updateProduct){
            $this->bx->call('crm.deal.productrows.set', ['id' => $dealId, 'rows' => $rows]);
        }*/
        return $rows;
    }
    
    //получаем список составляющих
    public function getProductComponents(int $productId): array
    {
        if ($productId == false) {
            return [];
        }
        $components = [];
        try {
            // Use catalog.product.get instead of crm.product.get
            $productComponent = $this->bx->call('catalog.product.get', [
                'id' => $productId
            ]);
            
            if ( ! empty($productComponent['product']['parentId']['value'])) {
                $productComponent = $this->bx->call('catalog.product.get', [
                    'id' => (int)$productComponent['product']['parentId']['value']
                ]);
            }
            $field = $this->cfg['UF_PRODUCT_COMPONENTS_FIELD'];
            if ( ! empty($productComponent['product'][$field])) {
                foreach ($productComponent['product'][$field] as $component) {
                    $components[] = $component['value'];
                }
            }
            if ( ! is_array($components)) {
                $components = [];
            }
        } catch (\Throwable $e) {
            $this->log->error('Не удалось проверить очередь производства', [
                'error' => $e->getMessage()
            ]);
        }
        return array_map('intval', $components);
    }
    
    public function getSmartProductId($componentId)
    {
        // Получаем свойство товара с минимальным количеством
        $product = $this->bx->call('crm.item.list', [
            'entityTypeId' => 1036,
            'filter'       => ['ID' => $componentId],
            'select'       => ['ID', 'NAME', $this->cfg['LIST_PROP_PRODUCT_ID'], '*']
        ]);
        $productId = ! empty($product['items'][0][$this->cfg['LIST_PROP_PRODUCT_ID']])
            ? $product['items'][0][$this->cfg['LIST_PROP_PRODUCT_ID']] : 0;
        
        return $productId;
    }
    
    public function getOrCreateCatalogProduct(array $item): ?int
    {
        if (empty($item['PRODUCT_NAME'])) return null;
        
        $iblockId = 15;
        $sectionId = 9;
        $name = trim($item['PRODUCT_NAME']);
        
        // Проверка по названию
        $exists = $this->bx->call('catalog.product.list', [
            'filter' => ['name' => $name, 'iblockId' => $iblockId],
            'select'=>['id', 'name', 'iblockId']
        ]);
        if (!empty($exists['products'][0]['id'])) {
            return (int)$exists['products'][0]['id'];
        }
        return null;
        
        $create = $this->bx->call('catalog.product.add', [
            'fields' => [
                'iblockId' => $iblockId,
                'iblockSectionId' => $sectionId,
                'name' => $name,
                'active' => 'Y',
                'type' => 3,
            ],
        ]);
        
        $productId = (int)$create['element']['id'];
        
        $createProductrow = $this->bx->call('crm.productrow.add', [
            'fields' => [
                'PRODUCT_ID' => $productId,
                'NAME' => $name,
                'active' => 'Y',
                "PRICE"=> $item['PRICE'],
                "CURRENCY"=> "RUB",
                "MEASURE"=> "PIECE",
                "QUANTITY"=> 0,
                'OWNER_ID' => 1,
                'OWNER_TYPE' => 3,
            ],
        ]);
        
        
        $create2 = $this->bx->call('crm.product.update', [ 'id'=> $productId,
            'fields' => [
                'PRODUCT_ROWS'=>[
                'PRODUCT_ID' => $createProductrow,
                'NAME' => $name,
                'active' => 'Y',
                "PRICE"=> $item['PRICE'],
                "CURRENCY"=> "RUB",
                "MEASURE"=> "PIECE",
                "QUANTITY"=> 0,
                'OWNER_ID' => 1,
                'OWNER_TYPE' => 3,
                ]
            ],
        ]);
        $productId = (int)$create2['element']['id'];
        
        //Добавляем цену
       /* $priceAdd = $this->bx->call('catalog.price.add', [
            'fields' => [
                'productId' => $productId,
                'catalogGroupId' => 1, // базовый тип цены
                'price' => $item['PRICE'],
                'currency' => 'RUB',
            ],
        ]);*/
        if (empty($priceAdd['price']['id'])) {
            $this->log->warning('Цена не добавлена', ['PRODUCT_ID' => $productId, 'response' => $priceAdd]);
        }
        return $productId;
    }
}
