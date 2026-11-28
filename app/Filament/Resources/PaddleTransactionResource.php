<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\BelongsToAdminModule;
use App\Filament\Resources\PaddleTransactionResource\Pages;
use App\Support\AdminModules;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Mansoor\Shared\Billing\Paddle\Models\PaddleTransaction;

// Read-only: Paddle charges, failed charges, refunds and chargebacks as Paddle reported them.
class PaddleTransactionResource extends Resource
{
    use BelongsToAdminModule;

    protected static string $adminModule = AdminModules::BILLING;

    protected static ?string $model = PaddleTransaction::class;

    protected static ?string $modelLabel = 'Paddle transaction';

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?string $navigationLabel = 'Paddle transactions';

    protected static ?int $navigationSort = 5;

    public const STATUS_COLORS = [
        'completed' => 'success',
        'pending' => 'info',
        'failed' => 'danger',
        'partially_refunded' => 'warning',
        'refunded' => 'gray',
        'chargeback' => 'danger',
    ];

    public static function canCreate(): bool
    {
        return false;
    }

    // Amounts are stored in the currency's minor unit.
    public static function money(int $minor, string $currency): string
    {
        $currency = strtoupper(trim($currency));

        return in_array($currency, ['JPY', 'KRW'], true)
            ? $currency.' '.number_format($minor)
            : $currency.' '.number_format($minor / 100, 2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('billed_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('user'))
            ->columns([
                TextColumn::make('user.name')->label('User')->weight('medium')->placeholder('Unlinked')
                    ->description(fn (PaddleTransaction $record) => $record->user?->email)
                    ->searchable(query: fn (Builder $query, string $search) => $query->whereHas('user', fn (Builder $user) => $user
                        ->where('name', 'ilike', "%{$search}%")->orWhere('email', 'ilike', "%{$search}%"))),
                TextColumn::make('grand_total')->label('Amount')->alignEnd()->sortable()
                    ->formatStateUsing(fn (int $state, PaddleTransaction $record) => self::money($state, $record->currency))
                    ->description(fn (PaddleTransaction $record) => $record->refunded_total > 0
                        ? 'Refunded '.self::money($record->refunded_total, $record->currency)
                        : null),
                TextColumn::make('status')->badge()->sortable()
                    ->formatStateUsing(fn (string $state) => ucfirst(str_replace('_', ' ', $state)))
                    ->color(fn (string $state) => self::STATUS_COLORS[$state] ?? 'gray'),
                TextColumn::make('origin')->badge()->color('gray')->placeholder('—')->toggleable(),
                TextColumn::make('invoice_number')->label('Invoice')->placeholder('—')->searchable(),
                TextColumn::make('billed_at')->label('Billed')->dateTime('d M Y, H:i')->sortable()->placeholder('—'),
                TextColumn::make('paddle_transaction_id')->label('Paddle')->fontFamily('mono')->copyable()->searchable()
                    ->description(fn (PaddleTransaction $record) => $record->paddle_subscription_id)
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(array_combine(
                    array_keys(self::STATUS_COLORS),
                    array_map(fn ($s) => ucfirst(str_replace('_', ' ', $s)), array_keys(self::STATUS_COLORS))
                )),
            ])
            ->recordUrl(fn (PaddleTransaction $record) => $record->user_id && AdminModules::allows(AdminModules::CUSTOMERS)
                ? UserResource::getUrl('edit', ['record' => $record->user_id])
                : null)
            ->emptyStateHeading('No Paddle transactions yet')
            ->emptyStateIcon('heroicon-o-banknotes');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPaddleTransactions::route('/'),
        ];
    }
}
