<?php
namespace Services;

use Lib\BitrixClient;

class NotificationService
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

    public function portalMessage(string $message, int $userId = null): void
    {
        $uid = $userId ?? ($this->cfg['NOTIFY']['ADMIN_USER_ID'] ?? null);
        if (!$uid) return;
        try {
            $this->bx->call('im.message.add', [
                'DIALOG_ID' => $uid,
                'MESSAGE'   => $message,
            ]);
        } catch (\Throwable $e) {
            $this->log->error('Notify portal failed', ['e' => $e->getMessage()]);
        }
    }
    public function dealTimeline(string $message, int $dealId = null)
    {
        try {
            $this->bx->call('crm.timeline.comment.add', [
                'fields' => [
                    'ENTITY_ID'   => $dealId,
                    'ENTITY_TYPE' => 'deal',
                    'COMMENT'     => $message,
                    'AUTHOR_ID'   => 1, // ID пользователя, от имени которого добавляется комментарий
                    'FILES'       => []
                ]
            ]);
        } catch (\Throwable $e) {
            $this->log->error('dealTimeline', ['e' => $e->getMessage()]);
        }
    }

    public function email(string $subject, string $body): void
    {
        // Простейшая отправка. На проде лучше использовать SMTP.
        foreach ($this->cfg['NOTIFY']['EMAILS'] ?? [] as $to) {
            @mail($to, $subject, $body);
        }
    }
}
