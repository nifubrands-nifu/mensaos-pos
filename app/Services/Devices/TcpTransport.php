<?php

namespace App\Services\Devices;

/** Raw TCP, as used by network receipt printers on port 9100. */
class TcpTransport implements Transport
{
    public function send(string $host, int $port, string $bytes, float $timeout): void
    {
        $errno = 0;
        $err = '';
        $fp = @stream_socket_client("tcp://{$host}:{$port}", $errno, $err, $timeout);
        if (! $fp) {
            throw new DeviceException("Could not connect to {$host}:{$port} ({$err}).");
        }
        try {
            stream_set_timeout($fp, (int) ceil($timeout));
            $len = strlen($bytes);
            $written = 0;
            while ($written < $len) {
                $n = @fwrite($fp, substr($bytes, $written));
                if ($n === false || $n === 0) {
                    throw new DeviceException("The device at {$host}:{$port} stopped accepting data.");
                }
                $written += $n;
            }
            fflush($fp);
        } finally {
            fclose($fp);
        }
    }

    public function probe(string $host, int $port, float $timeout): bool
    {
        $fp = @stream_socket_client("tcp://{$host}:{$port}", $errno, $err, $timeout);
        if (! $fp) {
            return false;
        }
        fclose($fp);

        return true;
    }
}
