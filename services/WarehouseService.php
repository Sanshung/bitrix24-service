<?php
namespace Services;

use Lib\BitrixClient;
use Exception;

class WarehouseService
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

    /**
     * Получите актуальные уровни запасов продукта на всех складах
     */
    public function getStockLevels(int $productId): array
    {
        try {
            $result = $this->bx->call('catalog.storeproduct.list', [
                'select' => ['ID', 'STORE_ID', 'AMOUNT'],
                'filter' => ['PRODUCT_ID' => $productId],
            ]);

            $stockLevels = [];
            foreach ($result as $item) {
                $stockLevels[$item['STORE_ID']] = (float)$item['AMOUNT'];
            }
            return $stockLevels;
        } catch (Exception $e) {
            $this->log->error('Не удалось получить уровни запасов', [
                'productId' => $productId,
                'error' => $e->getMessage()
            ]);
            return [];
        }
    }
    
    public function getList()
    {
        $arResul = [];
        $result = $this->bx->call('catalog.store.list', [
            'select' => ['id', 'title', 'address', 'active']
        ]);
        foreach ($result['stores'] as $item) {
            $arResul[$item['title']] = $item['id'];
        }
        return $arResul;
    }

    /**
     * Учет поступающих на склад товаров
     */
    public function income(int $warehouseId, int $prevWarehouseId = 0, int $productId, int $qty, array $additionalFields = []): bool
    {
        try {
            // Создать документ
            $document = $this->bx->call('catalog.document.add', [
                'fields' => array_merge([
                    'docType' => 'A',
                    'responsibleId' => '1',
                    'dateModify' => date('Y-m-d\TH:i:sP'),
                    'dateCreate' => date('Y-m-d\TH:i:sP'),
                    'createdBy' => '1',
                    'modifiedBy' => '1',
                    'currency' => 'RUB',
                    'status' => 'S',
                    'dateStatus' => date('Y-m-d\TH:i:sP'),
                    'dateDocument' => date('Y-m-d\TH:i:sP'),
                    'statusBy' => '1',
                    'total' => (string)$qty,
                    'commentary' => 'Auto-generated document',
                    'title' => 'Поступление товара ' . date('Y-m-d H:i:s'),
                ], $additionalFields)
            ]);
            $documentId = $document['document']['id'];
            if (!$documentId) {
                throw new Exception('Не удалось создать документ');
            }
            
            $documentContractor = $this->bx->call('catalog.documentcontractor.add', ['fields' => ['documentId' => $documentId, 'entityTypeId' => 3, 'entityId' => 1]]);
            
            if (!$documentContractor) {
                throw new Exception('Не удалось создать контракт');
            }

            // Добавить элемент в документ
            $elementResult = $this->bx->call('catalog.document.element.add', [
                'fields' => [
                    'docId' => $documentId,
                    'storeFrom' => $prevWarehouseId, // 0 для поступления на склад
                    'storeTo' => $warehouseId,
                    'elementId' => $productId,
                    'amount' => $qty,
                ],
            ]);
            
            if (!$elementResult['documentElement']) {
                throw new Exception('Не удалось добавить товар в документ');
            }

            //  провести документ
            $result = $this->bx->call('catalog.document.conduct', ['id' => $documentId]);
            
            if ($result === true) {
                $this->log->info('Доход от склада зарегистрирован', [
                    'warehouseId' => $warehouseId,
                    'productId' => $productId,
                    'qty' => $qty
                ]);
                return true;
            }
            
            throw new Exception('Не удалось провести документ');
            
        } catch (Exception $e) {
            $this->log->error('Складской доход не удался', [
                'warehouseId' => $warehouseId,
                'productId' => $productId,
                'qty' => $qty,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Перемещение запасов между складами
     */
    public function move(int $fromWarehouseId, int $toWarehouseId, int $productId, int $qty): bool
    {
        try {
            // Создать документ перемещения
            $documentId = $this->bx->call('catalog.document.add', [
                'fields' => [
                    'DOC_TYPE' => 'M', // Movement
                    'SITE_ID' => $this->cfg['SITE_ID'] ?? 's1',
                    'STATUS' => 'Y', // Active
                    'TITLE' => 'Auto-generated movement ' . date('Y-m-d H:i:s'),
                    'ITEMS' => [
                        [
                            'PRODUCT_ID' => $productId,
                            'AMOUNT' => $qty,
                            'STORE_FROM' => $fromWarehouseId,
                            'STORE_TO' => $toWarehouseId,
                        ]
                    ]
                ]
            ]);

            if (!$documentId) {
                throw new Exception('Не удалось создать документ о движении');
            }

            // Ведение документа
            $result = $this->bx->call('catalog.document.conduct', ['id' => $documentId]);
            
            if ($result === true) {
                $this->log->info('Перемещение запасов между складами', [
                    'fromWarehouseId' => $fromWarehouseId,
                    'toWarehouseId' => $toWarehouseId,
                    'productId' => $productId,
                    'qty' => $qty
                ]);
                return true;
            }
            
            throw new Exception('Не удалось провести документацию по перемещению');
            
        } catch (Exception $e) {
            $this->log->error('Переезд склада не удался', [
                'fromWarehouseId' => $fromWarehouseId,
                'toWarehouseId' => $toWarehouseId,
                'productId' => $productId,
                'qty' => $qty,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Проверьте, достаточно ли у нас запасов с учетом минимальных уровней.
     */
    public function checkStockAvailability(int $productId, int $requiredQty, array $excludeWarehouses = []): bool
    {
        $stockLevels = $this->getStockLevels($productId);
        $totalAvailable = 0;
        
        foreach ($stockLevels as $warehouseId => $qty) {
            if (in_array($warehouseId, $excludeWarehouses, true)) {
                continue;
            }
            
            // Получить минимальный уровень запасов для этого склада (если настроено)
            $minQty = $this->getMinimumStockLevel($warehouseId, $productId);
            $available = max(0, $qty - $minQty);
            $totalAvailable += $available;
            
            if ($totalAvailable >= $requiredQty) {
                return true;
            }
        }
        
        return $totalAvailable >= $requiredQty;
    }
    
    /**
     * Получить минимальный уровень запасов товара на складе
     */
    private function getMinimumStockLevel(int $warehouseId, int $productId): int
    {
        // Это можно реализовать, проверив настраиваемое поле для склада или товара.
        // На данный момент по умолчанию возвращается 0.
        return $this->cfg['DEFAULT_MIN_STOCK'] ?? 0;
    }
}
