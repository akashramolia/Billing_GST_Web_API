<?php

declare(strict_types=1);

namespace App\Filament\App\Support;

use Filament\Schemas\Schema;

/** Edit page of a record: a role with View but not Edit opens it read-only (module 30). */
trait ReadOnlyWithoutEdit
{
    protected function authorizeAccess(): void
    {
        static::getResource()::authorizeView($this->getRecord());
    }

    public function form(Schema $schema): Schema
    {
        return parent::form($schema)->disabled(! static::getResource()::canEdit($this->getRecord()));
    }

    protected function getFormActions(): array
    {
        return static::getResource()::canEdit($this->getRecord()) ? parent::getFormActions() : [];
    }

    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        static::getResource()::authorizeEdit($this->getRecord());
        parent::save($shouldRedirect, $shouldSendSavedNotification);
    }
}
