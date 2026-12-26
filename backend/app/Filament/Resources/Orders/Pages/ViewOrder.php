<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\BusinessAccount;
use App\Models\Order;
use App\Models\Refund;
use App\Models\Ticket;
use App\Services\RefundAdmin;
use App\Support\Money;
use DomainException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [$this->refundAction()];
    }

    /** Refund the whole order or chosen tickets. The service does the checks; this is only the form. */
    private function refundAction(): Action
    {
        return Action::make('refund')
            ->label('Refund')
            ->color('danger')
            ->modalHeading(fn (): string => 'Refund order '.$this->getRecord()->reference)
            ->modalDescription(fn (): string => RefundAdmin::policyHint($this->getRecord()))
            ->modalSubmitActionLabel('Issue refund')
            ->fillForm(fn (): array => ['tickets' => array_keys($this->refundableTickets())])
            ->schema([
                CheckboxList::make('tickets')
                    ->label('Tickets to refund')
                    ->options(fn (): array => $this->refundableTickets())
                    ->bulkToggleable()
                    ->required(),
                Select::make('reason')
                    ->label('Why')
                    ->options(Refund::REASONS)
                    ->required(),
                Textarea::make('note')
                    ->label('Note')
                    ->helperText('Required for "Other". Only staff see this.')
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->visible(fn (): bool => $this->canRefund())
            ->action(function (array $data): void {
                $order = $this->getRecord();

                try {
                    $refund = app(RefundAdmin::class)->refund(
                        $order,
                        self::admin(),
                        array_map('intval', $data['tickets'] ?? []),
                        (string) ($data['reason'] ?? ''),
                        $data['note'] ?? null,
                    );
                } catch (DomainException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                // Show the new statuses without leaving the page.
                $order->refresh();
                $order->unsetRelations();

                if ($refund->status === Refund::STATUS_SUCCEEDED) {
                    Notification::make()->title('Refund sent')->success()->send();
                } else {
                    Notification::make()
                        ->title('Refund recorded. The payment provider could not be reached, so it will be sent again automatically.')
                        ->warning()
                        ->send();
                }
            });
    }

    private function canRefund(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof BusinessAccount
            && $user->hasPermission('issue_refund')
            && $this->refundableTickets() !== [];
    }

    /** @return array<int, string> ticket id => label, for paid tickets that can still be refunded */
    private function refundableTickets(): array
    {
        /** @var Order $order */
        $order = $this->getRecord();

        if ($order->type !== Order::TYPE_PURCHASE
            || ! in_array($order->status, [Order::STATUS_PAID, Order::STATUS_PARTIALLY_REFUNDED], true)) {
            return [];
        }

        return $order->tickets()
            ->with('eventSeat')
            ->where('status', Ticket::STATUS_VALID)
            ->where('kind', Ticket::KIND_PAID)
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (Ticket $ticket): array => [
                $ticket->id => ($ticket->eventSeat?->seat_key ?? 'Standing').': '.$ticket->attendee_name
                    .' ('.Money::format((int) $ticket->price_paid_cents + (int) $ticket->tax_cents, $order->currency).' with tax)',
            ])
            ->all();
    }

    private static function admin(): BusinessAccount
    {
        /** @var BusinessAccount $user */
        $user = Filament::auth()->user();

        return $user;
    }
}
