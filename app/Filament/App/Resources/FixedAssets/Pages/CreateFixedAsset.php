<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\FixedAssets\Pages;

use App\Filament\App\Resources\FixedAssets\FixedAssetResource;
use App\Filament\App\Support\CreatesVoucher;
use Filament\Resources\Pages\CreateRecord;

class CreateFixedAsset extends CreateRecord
{
    use CreatesVoucher;

    protected static string $resource = FixedAssetResource::class;
}
