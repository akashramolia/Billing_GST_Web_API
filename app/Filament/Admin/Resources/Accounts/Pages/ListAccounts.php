<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\Accounts\Pages;

use App\Domain\Exceptions\DomainException;
use App\Domain\Saas\SubscriberAdmin;
use App\Filament\Admin\Resources\Accounts\AccountResource;
use App\Filament\Support\Records;
use App\Models\Plan;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;

/** Subscriber list with "Add subscriber" (T-046). */
class ListAccounts extends ListRecords
{
    protected static string $resource = AccountResource::class;

    /** A group admin sees how much of their plan is used. */
    public function getSubheading(): ?string
    {
        $me = AccountResource::me();
        $max = $me?->isGroupAdmin() ? $me->adminPlan?->limit('max_subscribers') : null;

        return $max === null ? null : "{$me->adminPlan->name} plan: {$me->managedAccounts()->count()} of {$max} subscribers.";
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('addSubscriber')->label('Add subscriber')->icon('heroicon-o-plus')
                ->modalHeading('Add subscriber')
                ->modalDescription('Creates the subscriber and its owner login. The owner email is treated as verified.')
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('business_name')->label('Business name')->required()->maxLength(150),
                        TextInput::make('name')->label('Owner name')->required()->maxLength(100),
                        TextInput::make('email')->label('Owner email')->email()->required()->maxLength(150)
                            ->unique(table: User::class, column: 'email'),
                        TextInput::make('mobile')->tel()->regex('/^[6-9]\d{9}$/')->maxLength(10)->unique('users', 'mobile')
                            ->validationMessages(['unique' => 'This mobile number is already registered.']),
                        Select::make('plan_id')->label('Plan')
                            ->options(fn () => Plan::options())
                            ->default(fn () => Plan::basic()->id)
                            ->helperText('With a group admin, Basic becomes the group admin\'s plan.')
                            ->required()->visible(fn () => (bool) AccountResource::me()?->isSuperAdmin()),
                        Select::make('admin_id')->label('Group admin')->placeholder('None')
                            ->options(fn () => User::query()->where('admin_role', User::ROLE_GROUP)->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all())
                            ->visible(fn () => (bool) AccountResource::me()?->isSuperAdmin()),
                        TextInput::make('password')->password()->revealable()->minLength(8)
                            ->helperText('Leave empty to email the owner a link to set their own password.'),
                    ]),
                ])
                ->action(function (array $data, Action $action): void {
                    try {
                        $account = app(SubscriberAdmin::class)->create(Records::as(auth()->user(), User::class), $data);
                    } catch (DomainException $e) {
                        Notification::make()->danger()->title($e->getMessage())->persistent()->send();
                        $action->halt();

                        return;
                    }
                    Notification::make()->success()->title('Subscriber added')
                        ->body(empty($data['password']) ? 'A set-password email was sent to '.$account->email.'.' : 'The owner can log in with the password you set.')
                        ->send();
                    $this->redirect(AccountResource::getUrl('view', ['record' => $account]));
                }),
        ];
    }
}
