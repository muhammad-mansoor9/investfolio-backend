<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\BelongsToAdminModule;
use App\Filament\Resources\PaddleSubscriptionResource\Pages;
use App\Models\SubscriptionPlanPrice;
use App\Support\AdminModules;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Mansoor\Shared\Billing\Paddle\Models\PaddleSubscription;
use Mansoor\Shared\Billing\Paddle\PaddleClient;
use Mansoor\Shared\Billing\Paddle\PaddleSync;
use Throwable;

// Read-only mirror of Paddle's subscriptions (package mansoor/laravel-shared). Changes are made in Paddle; "Sync from Paddle"
// re-reads one when a webhook was missed.
class PaddleSubscriptionResource extends Resource
{
    use BelongsToAdminModule;

    protected static string $adminModule = AdminModules::BILLING;

    protected static ?string $model = PaddleSubscription::class;

    protected static ?string $modelLabel = 'Paddle subscription';

    protected static ?string $navigationIcon = 'heroicon-o-arrow-path-rounded-square';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?string $navigationLabel = 'Paddle subscriptions';

    protected static ?int $navigationSort = 4;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        $prices = function () {
            static $prices;

            return $prices ??= SubscriptionPlanPrice::with('plan')->whereNotNull('paddle_price_id')->get()->keyBy('paddle_price_id');
        };

        return $table
            ->defaultSort('updated_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user'))
            ->columns([
                TextColumn::make('user.name')->label('User')->weight('medium')->placeholder('Unlinked')
                    ->description(fn (PaddleSubscription $record) => $record->user?->email)
                    ->searchable(query: fn (Builder $query, string $search) => $query->whereHas('user', fn (Builder $user) => $user
                        ->where('name', 'ilike', "%{$search}%")->orWhere('email', 'ilike', "%{$search}%"))),
                TextColumn::make('paddle_price_id')->label('Plan')
                    ->formatStateUsing(fn (?string $state) => $prices()->get($state)?->label() ?? $state)
                    ->placeholder('—'),
                TextColumn::make('status')->badge()->sortable()
                    ->formatStateUsing(fn (string $state) => ucfirst(str_replace('_', ' ', $state)))
                    ->color(fn (string $state) => UserSubscriptionResource::STATUS_COLORS[$state] ?? 'gray'),
                TextColumn::make('current_period_ends_at')->label('Period ends')->date('j M Y')->sortable()->placeholder('—'),
                TextColumn::make('scheduled_change_action')->label('Scheduled')->badge()->color('warning')
                    ->formatStateUsing(fn (string $state, PaddleSubscription $record) => ucfirst($state).' '.$record->scheduled_change_at?->format('j M'))
                    ->placeholder('—'),
                TextColumn::make('pending_action')->label('Pending')->badge()->color('danger')
                    ->tooltip('Refunded or charged back: paddle:reconcile cancels it in Paddle')
                    ->placeholder('—')->toggleable(),
                TextColumn::make('paddle_subscription_id')->label('Paddle')->fontFamily('mono')->copyable()->searchable()
                    ->description(fn (PaddleSubscription $record) => $record->paddle_customer_id),
                TextColumn::make('paddle_updated_at')->label('Paddle updated')->since()->dateTimeTooltip()->sortable()->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(array_combine(
                    PaddleSubscription::STATUSES,
                    array_map(fn ($s) => ucfirst(str_replace('_', ' ', $s)), PaddleSubscription::STATUSES)
                )),
                TernaryFilter::make('scheduled_change_action')->label('Change scheduled')->nullable(),
                TernaryFilter::make('pending_action')->label('Cancel pending')->nullable(),
            ])
            ->actions([
                Tables\Actions\Action::make('sync')
                    ->label('Sync from Paddle')
                    ->icon('heroicon-o-arrow-path')
                    ->iconButton()
                    ->action(function (PaddleSubscription $record) {
                        try {
                            app(PaddleSync::class)->applySubscription(app(PaddleClient::class)->getSubscription($record->paddle_subscription_id));
                            Notification::make()->title("{$record->paddle_subscription_id} is up to date")->success()->send();
                        } catch (Throwable $e) {
                            Notification::make()->title('Sync failed')->body($e->getMessage())->danger()->send();
                        }
                    }),
            ])
            ->recordUrl(fn (PaddleSubscription $record) => $record->user_id && AdminModules::allows(AdminModules::CUSTOMERS)
                ? UserResource::getUrl('edit', ['record' => $record->user_id])
                : null)
            ->emptyStateHeading('No Paddle subscriptions yet')
            ->emptyStateIcon('heroicon-o-arrow-path-rounded-square');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPaddleSubscriptions::route('/'),
        ];
    }
}
