<?php

class CustomSessionHandler implements SessionHandlerInterface
{
    /**
     * @var string
     */
    protected $savePath;

    public function __construct()
    {
        $this->savePath = dirname(__DIR__) . "/sessions";
        if (!is_dir($this->savePath)) {
            mkdir($this->savePath, 0777, true);
        }
    }
    
    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $file = $this->savePath . "/" . $id;
        if (!file_exists($file)) {
            return '';
        }
        $data = file_get_contents($file);
        return $data !== false ? (string) $data : '';
    }

    public function write(string $id, string $data): bool
    {
        $file = $this->savePath . "/" . $id;
        return file_put_contents($file, $data) !== false;
    }

    public function destroy(string $id): bool
    {
        $file = $this->savePath . "/" . $id;
        return file_exists($file) ? unlink($file) : true;
    }

    public function gc(int $max_lifetime): int|false
    {
        $count = 0;
        foreach (glob($this->savePath . "/*") as $file) {
            if (time() - filemtime($file) > $max_lifetime) {
                unlink($file);
                $count++;
            }
        }
        return $count;
    }
}

session_set_save_handler(new CustomSessionHandler(), true);