<?php

namespace App\Filament\Resources\Payouts\Tables;

use App\Models\Payout;
use App\Services\PayoutStatement;
use App\Support\Money;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PayoutsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['event.financialTerms', 'event.floorPlan.venue', 'organizer', 'recordedBy']))
            ->defaultSort('paid_on', 'desc')
            ->columns([
                TextColumn::make('event.title')->label('Event')->searchable()->wrap(),
                TextColumn::make('organizer.business_name')->label('Organizer')->searchable(),
                TextColumn::make('paid_on')->label('Paid on')->date('M j, Y')->sortable(),
                TextColumn::make('method')
                    ->formatStateUsing(fn (string $state): string => Payout::METHODS[$state] ?? $state)
                    ->badge()
                    ->color('gray'),
                TextColumn::make('reference')->searchable()->copyable(),
                TextColumn::make('net_cents')
                    ->label('Net paid')
                    ->weight('bold')
                    ->formatStateUsing(fn ($state, Payout $record): string => Money::format((int) $state, $record->currency))
                    ->sortable(),
                TextColumn::make('gross_cents')
                    ->label('Ticket sales')
                    ->formatStateUsing(fn ($state, Payout $record): string => Money::format((int) $state, $record->currency))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('refund_cents')
                    ->label('Refunds')
                    ->formatStateUsing(fn ($state, Payout $record): string => Money::format((int) $state, $record->currency))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('fee_cents')
                    ->label('Fees')
                    ->formatStateUsing(fn ($state, Payout $record): string => Money::format((int) $state, $record->currency))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('topup_cents')
                    ->label('Minimum top-up')
                    ->formatStateUsing(fn ($state, Payout $record): string => Money::format((int) $state, $record->currency))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('recordedBy.name')->label('Recorded by')->toggleable(isToggledHiddenByDefault: true),
                // A refund or sale after the payout was recorded changes the live statement.
                IconColumn::make('statement_changed')
                    ->label('Changed since')
                    ->state(fn (Payout $record): bool => PayoutStatement::forEvent($record->event)['net_cents'] !== (int) $record->net_cents)
                    ->boolean()
                    ->trueIcon('heroicon-o-exclamation-triangle')
                    ->trueColor('warning')
                    ->falseIcon('')
                    ->tooltip(fn (bool $state): ?string => $state
                        ? 'Sales or refunds changed after this payout was recorded. Settle the difference by hand.'
                        : null),
            ]);
    }
}