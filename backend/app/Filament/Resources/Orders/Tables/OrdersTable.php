<?php

namespace App\Filament\Resources\Orders\Tables;

use App\Models\Event;
use App\Models\Order;
use App\Support\Money;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('event'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('reference')->searchable()->copyable()->sortable(),
                TextColumn::make('event.title')->label('Event')->searchable()->wrap(),
                TextColumn::make('buyer_name')->label('Buyer')->searchable(),
                TextColumn::make('buyer_email')->label('Email')->searchable()->toggleable(),
                TextColumn::make('type')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => str($state)->replace('_', ' ')->title()->toString())
                    ->color('gray')
                    ->toggleable(),
                TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => str($state)->replace('_', ' ')->title()->toString())
                    ->color(fn (string $state): string => self::statusColor($state))
                    ->sortable(),
                TextColumn::make('tickets_count')->label('Tickets')->counts('tickets'),
                TextColumn::make('total_cents')
                    ->label('Total')
                    ->formatStateUsing(fn ($state, Order $record): string => Money::format((int) $state, $record->currency))
                    ->sortable(),
                // Shown in Toronto time. The venue's own time zone only matters for the event itself.
                TextColumn::make('paid_at')
                    ->label('Paid')
                    ->dateTime('M j, Y g:i A')
                    ->timezone('America/Toronto')
                    ->placeholder('Not paid')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        Order::STATUS_PENDING => 'Pending payment',
                        Order::STATUS_PAID => 'Paid',
                        Order::STATUS_CANCELLED => 'Cancelled',
                        Order::STATUS_PARTIALLY_REFUNDED => 'Partially refunded',
                        Order::STATUS_REFUNDED => 'Refunded',
                    ]),
                SelectFilter::make('type')
                    ->options([
                        Order::TYPE_PURCHASE => 'Purchase',
                        Order::TYPE_COMP => 'Comp',
                    ]),
                SelectFilter::make('event_id')
                    ->label('Event')
                    ->searchable()
                    ->options(fn (): array => Event::orderBy('title')->pluck('title', 'id')->all()),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            Order::STATUS_PAID => 'success',
            Order::STATUS_PENDING => 'warning',
            Order::STATUS_PARTIALLY_REFUNDED => 'info',
            Order::STATUS_REFUNDED => 'danger',
            default => 'gray',
        };
    }
}