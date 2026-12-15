<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Unit;
use Illuminate\Database\Seeder;

/** Global units with GST UQC mapping. */
class UnitsSeeder extends Seeder
{
    public const UNITS = [
        ['PCS', 'Pieces', 'PCS', 0], ['NOS', 'Numbers', 'NOS', 0], ['KG', 'Kilograms', 'KGS', 3], ['GM', 'Grams', 'GMS', 0],
        ['LTR', 'Litres', 'LTR', 3], ['ML', 'Millilitres', 'MLT', 0], ['MTR', 'Metres', 'MTR', 2], ['BOX', 'Box', 'BOX', 0],
        ['SET', 'Sets', 'SET', 0], ['PKT', 'Packets', 'PAC', 0], ['DOZ', 'Dozens', 'DOZ', 0], ['BAG', 'Bags', 'BAG', 0],
        ['BTL', 'Bottles', 'BTL', 0], ['CTN', 'Cartons', 'CTN', 0], ['SQF', 'Square Feet', 'SQF', 2], ['SQM', 'Square Metres', 'SQM', 2],
        ['TON', 'Metric Ton', 'MTS', 3], ['QTL', 'Quintal', 'QTL', 3], ['ROL', 'Rolls', 'ROL', 0], ['PAIR', 'Pairs', 'PRS', 0],
        ['HRS', 'Hours', 'OTH', 2], ['OTH', 'Others', 'OTH', 2],
    ];

    public function run(): void
    {
        foreach (self::UNITS as [$code, $name, $uqc, $decimals]) {
            Unit::withoutGlobalScopes()->updateOrCreate(
                ['company_id' => null, 'code' => $code],
                ['name' => $name, 'uqc' => $uqc, 'decimals' => $decimals],
            );
        }
    }
}
