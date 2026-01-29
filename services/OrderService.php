<?php
namespace Services;

use Lib\BitrixClient;

class OrderService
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

    public function getActiveDeals(): array
    {
        $stages = $this->cfg['ACTIVE_STAGES'] ?? ['NEW'];
        $result = [];
        $start = 0;
        do {
            $batch = $this->bx->call('crm.deal.list', [
                'filter' => ['STAGE_ID' => $stages, 'SOURCE_ID' => $this->cfg['SOURCE_ID']], //, 'ID' => 1497
                'select' => ['ID','TITLE','STAGE_ID'],
                'order'  => ['DATE_CREATE' => 'DESC'],
                'start'  => $start,
            ]);
            $items = $batch ?? [];
            $result = array_merge($result, $items);
            $start += 10;
        } while (!empty($items) && count($items) === 10);

        $this->log->info('Загружено активных сделок', ['count' => count($result)]);
        return $result;
    }
    
    public function setDealStage(int $dealId, string $stageId = 'UC_5S7V3V'): bool
    {
        if (!$dealId) {
            $this->log->error('Не передан ID сделки');
            return false;
        }
        
        // Вызов REST API Bitrix24
        $response = $this->bx->call('crm.deal.update', [
            'id' => $dealId,
            'fields' => [
                'STAGE_ID' => $stageId,
            ],
        ]);
        
        if (!empty($response['error'])) {
            $this->log->error('Ошибка при обновлении стадии сделки', [
                'dealId' => $dealId,
                'error' => $response['error_description'] ?? $response['error'],
            ]);
            return false;
        }
        
        $this->log->info('Стадия сделки успешно обновлена', [
            'dealId' => $dealId,
            'stageId' => $stageId,
        ]);
        
        return true;
    }
}
