<?php

namespace App\Modules\Inventory\Infrastructure\WarehouseCost;

use App\Modules\Inventory\Application\WarehouseCost\DomesticB007BillFileReader;
use App\Modules\Inventory\Application\WarehouseCost\WarehouseBillProviderAdapter;
use App\Modules\Inventory\Infrastructure\Models\Warehouse;
use InvalidArgumentException;

final class DomesticB007WarehouseBillProviderAdapter implements WarehouseBillProviderAdapter
{
    public function __construct(private readonly DomesticB007BillFileReader $reader){}
    public function key():string{return 'domestic-b007';}
    public function parserVersion():string{return DomesticB007BillFileReader::PARSER_VERSION;}
    public function assertWarehouse(Warehouse $warehouse):void
    {
        if(strtoupper((string)$warehouse->code)!=='FACTORY')throw new InvalidArgumentException('国内小包账单仅归中国工厂直发费用。');
    }
    public function read(string $path):array{return $this->reader->read($path);}
}
