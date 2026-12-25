<?php

declare(strict_types=1);

namespace App\Filament\App\Resources\FixedAssets\Pages;

use App\Filament\App\Resources\FixedAssets\FixedAssetResource;
use App\Filament\App\Support\EditsVoucher;
use Filament\Resources\Pages\EditRecord;

class EditFixedAsset extends EditRecord
{
    use EditsVoucher;

    protected static string $resource = FixedAssetResource::class;
}
