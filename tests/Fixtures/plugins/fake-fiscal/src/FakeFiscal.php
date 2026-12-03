<?php

namespace Plugins\FakeFiscal;

use App\Plugins\AbstractFiscalProvider;

class FakeFiscal extends AbstractFiscalProvider
{
    /** @var array<string, mixed>|\Throwable */
    public static $result = ['ok' => true, 'message' => 'ok', 'reference' => 'FAKE-1'];

    public static array $seen = [];

    public function submit(array $receipt): array
    {
        self::$seen[] = $receipt;
        if (self::$result instanceof \Throwable) {
            throw self::$result;
        }

        return self::$result;
    }

    public function test(): array
    {
        return ['ok' => true, 'message' => 'fine'];
    }
}
