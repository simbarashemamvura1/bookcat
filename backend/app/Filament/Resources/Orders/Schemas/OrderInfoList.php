<?php

namespace App\Filament\Resources\Orders\Schemas;

use App\Filament\Resources\Orders\Tables\OrdersTable;
use App\Models\Order;
use App\Models\Ticket;
use App\Support\Money;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class OrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $label = fn (string $state): string => str($state)->replace('_', ' ')->title()->toString();

        return $schema
            ->components([
                Section::make('Order')
                    ->schema([
                        TextEntry::make('reference')->copyable(),
                        TextEntry::make('status')
                            ->badge()
                            ->formatStateUsing($label)
                            ->color(fn (string $state): string => OrdersTable::statusColor($state)),
                        TextEntry::make('type')->badge()->formatStateUsing($label)->color('gray'),
                        TextEntry::make('event.title')->label('Event'),
                        TextEntry::make('buyer_name')->label('Buyer'),
                        TextEntry::make('buyer_email')->label('Buyer email')->copyable(),
                        TextEntry::make('paid_at')
                            ->label('Paid')
                            ->dateTime('M j, Y g:i A')
                            ->timezone('America/Toronto')
                            ->placeholder('Not paid'),
                        TextEntry::make('coupon.code')->label('Coupon')->placeholder('None'),
                    ])
                    ->columns(3),

                Section::make('Money')
                    ->schema([
                        TextEntry::make('subtotal_cents')
                            ->label('Ticket prices')
                            ->formatStateUsing(fn ($state, Order $record): string => Money::format((int) $state, $record->currency)),
                        TextEntry::make('discount_cents')
                            ->label('Coupon discount')
                            ->formatStateUsing(fn ($state, Order $record): string => Money::format((int) $state, $record->currency)),
                        TextEntry::make('total_cents')
                            ->label('Buyer paid')
                            ->weight('bold')
                            ->formatStateUsing(fn ($state, Order $record): string => Money::format((int) $state, $record->currency)),
                    ])
                    ->columns(3),

                Section::make('Tickets')
                    ->description(fn (Order $record): string => 'Amounts are in '.$record->currency.'.')
                    ->schema([
                        RepeatableEntry::make('tickets')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('attendee_name')->label('Attendee'),
                                TextEntry::make('attendee_email')->label('Email')->placeholder('None'),
                                TextEntry::make('eventSeat.seat_key')->label('Seat')->placeholder('Standing'),
                                TextEntry::make('status')
                                    ->badge()
                                    ->formatStateUsing($label)
                                    ->color(fn (string $state): string => match ($state) {
                                        Ticket::STATUS_VALID => 'success',
                                        Ticket::STATUS_REFUNDED => 'danger',
                                        Ticket::STATUS_PENDING => 'warning',
                                        default => 'gray',
                                    }),
                                TextEntry::make('price_paid_cents')->label('Paid')->formatStateUsing(fn ($state): string => Money::amount((int) $state)),
                                TextEntry::make('bookcat_fee_cents')->label('Bookcat fee')->formatStateUsing(fn ($state): string => Money::amount((int) $state)),
                                TextEntry::make('processing_fee_cents')->label('Processing fee')->formatStateUsing(fn ($state): string => Money::amount((int) $state)),
                            ])
                            ->columns(4),
                    ]),

                Section::make('Payments')
                    ->description(fn (Order $record): string => 'Amounts are in '.$record->currency.'.')
                    ->schema([
                        RepeatableEntry::make('payments')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('provider'),
                                TextEntry::make('provider_reference')->label('Reference')->copyable(),
                                TextEntry::make('status')->badge()->formatStateUsing($label),
                                TextEntry::make('amount_cents')->label('Amount')->formatStateUsing(fn ($state): string => Money::amount((int) $state)),
                                TextEntry::make('refunded_cents')->label('Refunded')->formatStateUsing(fn ($state): string => Money::amount((int) $state)),
                                TextEntry::make('succeeded_at')
                                    ->label('Succeeded')
                                    ->dateTime('M j, Y g:i A')
                                    ->timezone('America/Toronto')
                                    ->placeholder('Not yet'),
                            ])
                            ->columns(3),
                    ]),
            ]);
    }
}