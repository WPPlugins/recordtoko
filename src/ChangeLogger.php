<?php
namespace RecordToko;
interface ChangeLogger {
    public function log( string $sku, string $action, string $detail ): void;
}
