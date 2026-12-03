<?php

namespace App\Services\Devices;

/** How bytes reach a network device. Swapped for a fake in tests. */
interface Transport
{
    /** Sends raw bytes. @throws DeviceException when the device cannot be reached or the write fails */
    public function send(string $host, int $port, string $bytes, float $timeout): void;

    /** Whether something accepts a connection on host:port. */
    public function probe(string $host, int $port, float $timeout): bool;
}
