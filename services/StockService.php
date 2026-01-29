<?php
namespace Services;

use Lib\BitrixClient;

class StockService
{
    private BitrixClient $bx;
    private LoggerService $log;
    private array $cfg;
    private array $warehouseCache = [];
    private array $productCache = [];

    public function __construct(BitrixClient $bx, LoggerService $log, array $cfg)
    {
        $this->bx = $bx;
        $this->log = $log;
        $this->cfg = $cfg;
    }

    /**
     * Получает информацию о наличии компонента на всех складах
     * 
     * @param int $componentId ID компонента (товара)
     * @return array [
     *     'component_id' => int,
     *     'available' => int,    // Общее доступное количество на всех складах
     *     'min_required' => int, // Минимально необходимое количество
     *     'warehouses' => array  // Детали по каждому складу
     * ]
     */
    public function getComponentStock(int $componentId): array
    {
        try {
            // Получаем минимальное необходимое количество из настроек или свойств товара
            $minRequired = $this->getMinRequiredQuantity($componentId);
            
            // Получаем остатки по всем складам
            $stockData = $this->getStockData($componentId);

            // Агрегируем общее доступное количество
            $totalAvailable = array_sum(array_column($stockData, 'amount'));
            
            return [
                'component_id' => $componentId,
                'available' => $totalAvailable,
                'min_required' => $minRequired,
                'warehouses' => $stockData
            ];
            
        } catch (\Exception $e) {
            $this->log->error('Ошибка при получении остатков', [
                'component_id' => $componentId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            // В случае ошибки возвращаем нулевые остатки
            return [
                'component_id' => $componentId,
                'available' => 0,
                'min_required' => 0,
                'warehouses' => [],
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Получает информацию названия склада
     *
     * @param int $componentId ID компонента (товара)
     */
    public function getComponentStockName(int $componentId): array
    {
        try {
            // Получаем свойство товара с минимальным количеством
            $product = $this->bx->call('crm.item.list', [
                'entityTypeId' => 1036,
                'filter' => ['ID' => $componentId],
                'select' => ['ID', 'NAME', $this->cfg['LIST_PROP_STOCK'], '*']
            ]);
            
            $fieldInfo = $this->bx->call('crm.item.fields', [
                'entityTypeId' => 1036, // ID смарт-процесса
            ]);
            
            $arStocksValue = !empty($product['items'][0][$this->cfg['LIST_PROP_STOCK']]) ? $product['items'][0][$this->cfg['LIST_PROP_STOCK']] : [];
            
            // сначала делаем удобный словарь ID => VALUE
            $map = [];
            foreach ($fieldInfo['fields']['ufCrm5Workshop']['items'] as $item) {
                $map[$item['ID']] = $item['VALUE'];
            }

// теперь формируем результат только для нужных ID
            $result = [];
            foreach ($arStocksValue as $id) {
                if (isset($map[$id])) {
                    $result[$id] = $map[$id];
                }
            }
            
            return $result;
            
        } catch (\Exception $e) {
            $this->log->warning('Не удалось получить минимальное количество', [
                'component_id' => $componentId,
                'error' => $e->getMessage()
            ]);
            return []; // Значение по умолчанию
        }
    }
    
    function getPrevAndNext($store, $currentKey)
    {
        $prevValue = null;
        $nextValue = null;
        $nextId = null;
        
        foreach ($store as $key => $item) {
            if ($key == $currentKey) {
                $prevValue = $item;
                break;
            }
            $prevValue = $key;
        }
        $currentKey2 = false;
        foreach ($store as $key => $item) {
            if ($currentKey2) {
                $nextValue = $item;
                $nextId = $key;
                break;
            }
            if ($key == $currentKey) {
                $currentKey2 = true;
            }
        }

// Результат: либо предыдущее, либо следующее значение
        return ['prev' => $prevValue, 'next' => $nextValue, 'next_id' => $nextId];
    }
    /**
     * Получает минимально необходимое количество для компонента
     */
    private function getMinRequiredQuantity(int $componentId): int
    {
        // Пробуем получить из кэша
        if (isset($this->productCache[$componentId]['min_quantity'])) {
            return $this->productCache[$componentId]['min_quantity'];
        }
        
        try {
            // Получаем свойство товара с минимальным количеством
            $product = $this->bx->call('crm.item.list', [
                'entityTypeId' => 1036,
                'filter' => ['ID' => $componentId],
                'select' => ['ID', 'NAME', $this->cfg['LIST_PROP_MIN'],$this->cfg['LIST_PROP_COMPLECT_COUNT'], '*']
            ]);
            $minQuantity = !empty($product['items'][0][$this->cfg['LIST_PROP_MIN']]) ? $product['items'][0][$this->cfg['LIST_PROP_MIN']] : 1;
            $complectQuantity = !empty($product['items'][0][$this->cfg['LIST_PROP_COMPLECT_COUNT']]) ? $product['items'][0][$this->cfg['LIST_PROP_COMPLECT_COUNT']] : 1;
            
            // Сохраняем в кэш
            $this->productCache[$componentId] = [
                'min_quantity' => $minQuantity, // * $complectQuantity
            ];
            
            return $minQuantity;
            
        } catch (\Exception $e) {
            $this->log->warning('Не удалось получить минимальное количество', [
                'component_id' => $componentId,
                'error' => $e->getMessage()
            ]);
            return 10; // Значение по умолчанию
        }
    }
    
    /**
     * Получает данные об остатках по всем складам
     */
    private function getStockData(int $componentId): array
    {
        if (isset($this->warehouseCache[$componentId])) {
            return $this->warehouseCache[$componentId];
        }
        
        try {
            // Получаем список всех складов
            //$warehouses = $this->getWarehouses();
            $stockData = [];
            
            // Получаем свойство товара с минимальным количеством
            $product = $this->bx->call('crm.item.list', [
                'entityTypeId' => 1036,
                'filter' => ['ID' => $componentId],
                'select' => ['ID', 'NAME', $this->cfg['LIST_PROP_MIN'], '*']
            ]);
            $productId = !empty($product['items'][0][$this->cfg['LIST_PROP_PRODUCT_ID']]) ? $product['items'][0][$this->cfg['LIST_PROP_PRODUCT_ID']] : 0;
            
            if($productId == false){
                return $stockData;
            }
            // Получаем остатки по каждому складу
            /*foreach ($warehouses as $warehouseId => $warehouseName) {
                
                $stock = $this->getStockForAllWarehouse($productId);
                if ($stock !== null) {
                    $stockData[] = $stock;
                }
            }*/
            
            //по всем складам
            $stockData = $this->getStockForAllWarehouse($productId);
            
            // Кэшируем результат
            $this->warehouseCache[$componentId] = $stockData;
            
            return $stockData;
            
        } catch (\Exception $e) {
            $this->log->error('Ошибка при получении данных по складам', [
                'component_id' => $componentId,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }
    
    /**
     * Получает список всех складов
     */
    private function getWarehouses(): array
    {
        static $warehouses = null;
        
        if ($warehouses === null) {
            try {
                $result = $this->bx->call('catalog.warehouse.getlist', [
                    'select' => ['ID', 'TITLE'],
                    'filter' => ['ACTIVE' => 'Y']
                ]);
                
                $warehouses = [];
                foreach ($result as $warehouse) {
                    $warehouses[$warehouse['ID']] = $warehouse['TITLE'];
                }
                
                // Добавляем склады из конфига, если они не были найдены через API
                foreach ($this->cfg['WAREHOUSES'] ?? [] as $name => $id) {
                    if (!isset($warehouses[$id])) {
                        $warehouses[$id] = $name;
                    }
                }
                
            } catch (\Exception $e) {
                $this->log->error('Не удалось получить список складов', [
                    'error' => $e->getMessage()
                ]);
                // Возвращаем склады из конфига в крайнем случае
                return $this->cfg['WAREHOUSES'] ?? [1 => 'Основной склад'];
            }
        }
        
        return $warehouses;
    }
    
    /**
     * Получает остатки по конкретному складу
     */
    private function getStockForWarehouse(int $componentId, int $warehouseId, string $warehouseName): ?array
    {
        try {
            // Получаем остатки товара на складе
            $stock = $this->bx->call('catalog.storeproduct.list', [
                'filter' => [
                    'productId' => $componentId,
                    'storeId' => $warehouseId
                ],
                'select' => [
                    'id',
                    'productId',
                    'storeId',
                    'amount'
                ],
            ]);
            $available = 0;
            $reserved = 0;
            
            if (!empty($stock)) {
                $item = reset($stock);
                $available = (float)($item['AMOUNT'] ?? 0);
                $reserved = (float)($item['QUANTITY_RESERVED'] ?? 0);
            }
            
            return [
                'warehouse_id' => $warehouseId,
                'warehouse_name' => $warehouseName,
                'available' => max(0, $available - $reserved),
                'total' => $available,
                'reserved' => $reserved
            ];
            
        } catch (\Exception $e) {
            $this->log->warning('Ошибка при получении остатков со склада', [
                'component_id' => $componentId,
                'warehouse_id' => $warehouseId,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }
    
    /**
     * Получает остатки по всем складам
     */
    private function getStockForAllWarehouse(int $componentId): ?array
    {
        try {
            
            // Получаем остатки товара на складе
            $stock = $this->bx->call('catalog.storeproduct.list', [
                'filter' => [
                    'productId' => $componentId
                ],
                'select' => [
                    'id',
                    'productId',
                    'storeId',
                    'amount'
                ],
            ]);
            return $stock['storeProducts'];
            
            return [
                'warehouse_id' => $warehouseId,
                //'warehouse_name' => $warehouseName,
                'available' => max(0, $available - $reserved),
                'total' => $available,
                'reserved' => $reserved
            ];
            
        } catch (\Exception $e) {
            $this->log->warning('Ошибка при получении остатков со склада', [
                'component_id' => $componentId,
                'error' => $e->getMessage()
            ]);
            return null;
        }
    }
    
    public function getProductID($id)
    {
        
        $result = $this->bx->call('catalog.catalog.isOffers',
            [
                'id' => 15
            ]
        );
        $result = $this->bx->call('catalog.product.offer.list', [
            'filter' => [
            'id' => $id,
            "iblockId" => 15,
            ],
            'select' => ["id",
                         "iblockId", "*"]
        ]);
        
        return (int)$result['sku']['id'];
    }
    
    public function getOrgStructure(): array
    {
        $result = [];
        
        // Получаем все отделы
        $departments = $this->bx->call('department.get', []);
        
        if (empty($departments) || isset($departments['error'])) {
            $this->log->error('Не удалось получить список отделов', $departments);
            return $result;
        }
        foreach ($departments as $dept) {
            $deptName = $dept['NAME'] ?? '';
            $deptId = $dept['ID'] ?? null;
            
            if (!$deptId || !$deptName) {
                continue;
            }
            
            // Получаем сотрудников отдела
            $employees = $this->bx->call('user.get', [
                'filter' => ['UF_DEPARTMENT' => $deptId],
                'select' => ['ID', 'NAME', 'LAST_NAME', 'UF_HEAD']
            ]);
            
            if (empty($employees) || isset($employees['error'])) {
                continue;
            }
            $result[$deptName] = $employees[0]['ID'];
        }
        
        //$this->log->info('Оргструктура загружена', ['count' => count($result)]);
        return $result;
    }
}
