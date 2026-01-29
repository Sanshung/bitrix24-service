<?php
namespace Services;

class LoggerService
{
    private string $file;

    public function __construct(string $file)
    {
        $this->file = $file;
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
    }

    public function info(string $msg, array $ctx = []): void
    {
        echo '<pre>'; print_r([$msg => $ctx]); echo '</pre>';
        $this->write('INFO', $msg, $ctx);
    }

    public function error(string $msg, array $ctx = []): void
    {
        echo '<pre>'; print_r([$msg => $ctx]); echo '</pre>';
        $this->write('ERROR', $msg, $ctx);
    }

    private function write(string $level, string $msg, array $ctx): void
    {
        $line = sprintf(
            "[%s] %s %s %s
",
            date('Y-m-d H:i:s'),
            $level,
            $msg,
            $ctx ? json_encode($ctx, JSON_UNESCAPED_UNICODE) : ''
        );
        file_put_contents($this->file, $line, FILE_APPEND);
    }
}
