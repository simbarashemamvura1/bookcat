<?php

namespace App\Filament\Resources\Events\Tables;

use App\Models\BusinessAccount;
use App\Models\Event;
use App\Models\Payout;
use App\Services\EventAdmin;
use App\Services\EventFinancialsAdmin;
use App\Services\PayoutAdmin;
use App\Services\PayoutStatement;
use App\Support\Money;
use Closure;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class EventsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['organizer', 'floorPlan.venue']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('title')->searchable()->sortable()->wrap(),
                TextColumn::make('organizer.business_name')->label('Organizer')->searchable(),
                TextColumn::make('starts_at')
                    ->label('Starts')
                    ->dateTime('M j, Y g:i A')
                    ->timezone(fn (Event $record): string => $record->venue?->timezone ?? 'UTC')
                    ->sortable(),
                TextColumn::make('currency'),
                TextColumn::make('stage')
                    ->label('Stage')
                    ->state(fn (Event $record): string => self::stage($record))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'On sale' => 'success',
                        'Public', 'Activated', 'Approved' => 'info',
                        'Sales frozen', 'Rejected' => 'danger',
                        'Sold out' => 'warning',
                        default => 'gray',
                    }),
                IconColumn::make('is_public')
                    ->label('Public')
                    ->state(fn (Event $record): bool => $record->made_public_at !== null)
                    ->boolean(),
                IconColumn::make('is_bookable')
                    ->label('Bookable')
                    ->state(fn (Event $record): bool => $record->made_bookable_at !== null)
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('review_status')
                    ->label('Review')
                    ->options([
                        Event::REVIEW_DRAFT => 'Draft',
                        Event::REVIEW_SUBMITTED => 'Submitted',
                        Event::REVIEW_APPROVED => 'Approved',
                        Event::REVIEW_REJECTED => 'Rejected',
                    ]),
            ])
            ->recordActions([
                EditAction::make(),
                ActionGroup::make([
                    self::setPricesAction(),

                    self::gate('approve', 'Approve', 'approve_event',
                        fn (Event $e) => in_array($e->review_status, [Event::REVIEW_DRAFT, Event::REVIEW_SUBMITTED], true),
                        'Event approved', 'approve', 'success',
                        'Every seat must have a price. After approval the seat layout and prices are locked.'),

                    self::rejectAction(),

                    self::gate('markFeePaid', 'Mark creation fee paid', 'activate_event',
                        fn (Event $e) => ! $e->is_free && $e->creation_fee_paid_at === null,
                        'Creation fee marked as paid', 'markCreationFeePaid', 'gray',
                        'Only do this once the fee has actually been received.'),

                    self::gate('activate', 'Activate', 'activate_event',
                        fn (Event $e) => $e->isApproved() && ! $e->isActivated(),
                        'Event activated', 'activate', 'success'),

                    self::gate('deactivate', 'Deactivate', 'activate_event',
                        fn (Event $e) => $e->isActivated(),
                        'Event deactivated', 'deactivate', 'danger',
                        'This hides the event from the public, even if it is marked Public.'),

                    self::gate('makePublic', 'Make public', 'create_event_directly',
                        fn (Event $e) => $e->made_public_at === null,
                        'Event is now public', 'makePublic', 'success'),

                    self::gate('makePrivate', 'Make private', 'create_event_directly',
                        fn (Event $e) => $e->made_public_at !== null,
                        'Event is now private', 'makePrivate', 'gray',
                        'Visitors will no longer see this event.'),

                    self::gate('makeBookable', 'Make bookable', 'create_event_directly',
                        fn (Event $e) => $e->made_bookable_at === null,
                        'Event is now bookable', 'makeBookable', 'success'),

                    self::gate('makeNotBookable', 'Stop bookings', 'create_event_directly',
                        fn (Event $e) => $e->made_bookable_at !== null,
                        'Bookings turned off', 'makeNotBookable', 'gray',
                        'Nobody will be able to buy tickets until it is made bookable again.'),

                    self::gate('freeze', 'Freeze sales', 'freeze_event_booking',
                        fn (Event $e) => $e->made_bookable_at !== null && $e->sales_status === Event::SALES_OPEN,
                        'Sales frozen', 'freeze', 'danger',
                        'Buyers cannot start new purchases until sales are reactivated.'),

                    self::gate('reactivate', 'Reactivate sales', 'reactivate_event',
                        fn (Event $e) => $e->sales_status === Event::SALES_FROZEN,
                        'Sales reactivated', 'reactivate', 'success'),

                    self::feeTermsAction(),
                    self::statementAction(),
                    self::recordPayoutAction(),
                ]),
            ]);
    }

    /** A one-word summary of how far the event has got through the gates. */
    private static function stage(Event $event): string
    {
        if ($event->sales_status === Event::SALES_FROZEN) {
            return 'Sales frozen';
        }

        if ($event->sales_status === Event::SALES_SOLD_OUT) {
            return 'Sold out';
        }

        if ($event->isPurchasable()) {
            return 'On sale';
        }

        if ($event->isVisibleToPublic()) {
            return 'Public';
        }

        if ($event->isActivated()) {
            return 'Activated';
        }

        if ($event->isApproved()) {
            return 'Approved';
        }

        return str($event->review_status)->title()->toString();
    }

    /** One release-step button: permission, visibility rule, optional confirmation, and the service call. */
    private static function gate(
        string $name,
        string $label,
        string $permission,
        Closure $visibleWhen,
        string $success,
        string $method,
        string $color = 'gray',
        ?string $confirm = null,
    ): Action {
        $action = Action::make($name)
            ->label($label)
            ->color($color)
            ->visible(fn (Event $record): bool => self::can($permission) && $visibleWhen($record))
            ->action(fn (Event $record) => self::perform(
                $success,
                fn () => app(EventAdmin::class)->{$method}($record, self::admin()),
            ));

        if ($confirm !== null) {
            $action->requiresConfirmation()->modalDescription($confirm);
        }

        return $action;
    }

    private static function rejectAction(): Action
    {
        return Action::make('reject')
            ->label('Reject')
            ->color('danger')
            ->modalHeading('Reject this event')
            ->schema([
                Textarea::make('note')->label('Reason')->required()->maxLength(2000),
            ])
            ->visible(fn (Event $record): bool => self::can('approve_event')
                && in_array($record->review_status, [Event::REVIEW_DRAFT, Event::REVIEW_SUBMITTED], true))
            ->action(fn (array $data, Event $record) => self::perform(
                'Event rejected',
                fn () => app(EventAdmin::class)->reject($record, self::admin(), $data['note']),
            ));
    }

    private static function setPricesAction(): Action
    {
        return Action::make('setPrices')
            ->label('Set prices')
            ->modalHeading('Set ticket prices by section')
            ->modalDescription(fn (Event $record): string => 'Prices are in '.$record->currency.'. Every seat in a section gets the same price. Enter 0 for free.')
            ->fillForm(fn (Event $record): array => ['prices' => self::sectionRows($record)])
            ->schema([
                Repeater::make('prices')
                    ->hiddenLabel()
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->schema([
                        TextInput::make('section')->readOnly(),
                        TextInput::make('seats')->label('Seats')->readOnly(),
                        TextInput::make('price')->label('Price')->numeric()->minValue(0)->step(0.01)->required(),
                    ])
                    ->columns(3),
            ])
            ->visible(fn (Event $record): bool => self::can('create_event_directly')
                && $record->review_status === Event::REVIEW_DRAFT)
            ->action(function (array $data, Event $record) {
                $prices = collect($data['prices'])
                    ->map(fn (array $row): array => [
                        'section' => (string) $row['section'],
                        'cents' => (int) round(((float) $row['price']) * 100),
                    ])
                    ->all();

                self::perform('Prices saved', fn () => app(EventAdmin::class)->setSectionPrices($record, self::admin(), $prices));
            });
    }

    /** Edit one event's fee terms. Tickets already sold keep the fees they were sold with. */
    private static function feeTermsAction(): Action
    {
        return Action::make('feeTerms')
            ->label('Fee terms')
            ->modalHeading('Fee terms for this event')
            ->modalDescription('Changes apply to tickets sold from now on. Tickets already sold keep the fees they were sold with. The minimum charge and payout delay are applied when the payout is recorded.')
            ->fillForm(fn (Event $record): array => self::termsFormData($record))
            ->schema([
                TextInput::make('creation_fee')->label('Creation fee')->numeric()->minValue(0)->step(0.01)->prefix('$')->required(),
                TextInput::make('ticket_fee_flat')->label('Flat Bookcat fee per ticket')->numeric()->minValue(0)->step(0.01)->prefix('$')->required(),
                TextInput::make('ticket_fee_pct')->label('Bookcat fee on the ticket price')->numeric()->minValue(0)->maxValue(50)->step(0.01)->suffix('%')->required(),
                TextInput::make('processing_fee_pct')->label('Processing fee')->numeric()->minValue(0)->maxValue(50)->step(0.01)->suffix('%')->required(),
                TextInput::make('minimum_charge')
                    ->label('Minimum charge')
                    ->helperText('If Bookcat\'s ticket fees for the event come to less than this, the gap is deducted from the payout. Enter 0 for no minimum.')
                    ->numeric()->minValue(0)->step(0.01)->prefix('$')->required(),
                TextInput::make('payout_delay')->label('Payout delay (business days after the event ends)')->numeric()->integer()->minValue(0)->maxValue(90)->required(),
            ])
            ->visible(fn (Event $record): bool => self::can('override_financial_terms') && ! $record->is_free)
            ->action(function (array $data, Event $record) {
                $values = [
                    'creation_fee_cents' => (int) round(((float) $data['creation_fee']) * 100),
                    'ticket_fee_flat_cents' => (int) round(((float) $data['ticket_fee_flat']) * 100),
                    'ticket_fee_bps' => (int) round(((float) $data['ticket_fee_pct']) * 100),
                    'processing_fee_bps' => (int) round(((float) $data['processing_fee_pct']) * 100),
                    'minimum_charge_cents' => (int) round(((float) $data['minimum_charge']) * 100),
                    'payout_delay_business_days' => (int) $data['payout_delay'],
                ];

                self::perform('Fee terms saved', fn () => app(EventFinancialsAdmin::class)->updateTerms($record, self::admin(), $values));
            });
    }

    /** @return array<string, float|int> */
    private static function termsFormData(Event $event): array
    {
        $terms = $event->financialTerms;

        return [
            'creation_fee' => ((int) $terms?->creation_fee_cents) / 100,
            'ticket_fee_flat' => ((int) $terms?->ticket_fee_flat_cents) / 100,
            'ticket_fee_pct' => ((int) $terms?->ticket_fee_bps) / 100,
            'processing_fee_pct' => ((int) $terms?->processing_fee_bps) / 100,
            'minimum_charge' => ((int) $terms?->minimum_charge_cents) / 100,
            'payout_delay' => (int) $terms?->payout_delay_business_days,
        ];
    }

    /** A read-only look at what the organizer is owed right now. */
    private static function statementAction(): Action
    {
        return Action::make('statement')
            ->label('Payout statement')
            ->modalHeading(fn (Event $record): string => 'Payout statement: '.$record->title)
            ->modalDescription(fn (Event $record): HtmlString => self::statementHtml($record))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->visible(fn (): bool => self::can('record_manual_payout'));
    }

    private static function recordPayoutAction(): Action
    {
        return Action::make('recordPayout')
            ->label('Record payout')
            ->color('success')
            ->modalHeading('Record a payout')
            ->modalDescription(fn (Event $record): HtmlString => self::statementHtml($record))
            ->schema([
                DatePicker::make('paid_on')->label('Date paid')->default(now())->maxDate(now())->required(),
                Select::make('method')->label('How it was paid')->options(Payout::METHODS)->required(),
                TextInput::make('reference')->label('Reference')->helperText('Transfer or cheque number.')->required()->maxLength(100),
                Textarea::make('notes')->rows(2)->maxLength(1000),
            ])
            ->visible(fn (Event $record): bool => self::can('record_manual_payout')
                && ($record->ends_at ?? $record->starts_at)?->isPast() === true
                && ! Payout::where('event_id', $record->id)->exists())
            ->action(fn (array $data, Event $record) => self::perform(
                'Payout recorded',
                fn () => app(PayoutAdmin::class)->record($record, self::admin(), $data),
            ));
    }

    private static function statementHtml(Event $event): HtmlString
    {
        $s = PayoutStatement::forEvent($event);
        $c = $s['currency'];

        $row = fn (string $label, string $value, bool $strong = false): string => '<div style="display:flex;justify-content:space-between;gap:16px;padding:3px 0;'
            .($strong ? 'font-weight:700;border-top:1px solid #d1d5db;margin-top:6px;padding-top:8px;' : '')
            .'"><span>'.e($label).'</span><span>'.e($value).'</span></div>';

        $html = '<div style="text-align:left">'
            .$row('Ticket sales ('.$s['tickets'].' paid tickets)', Money::format($s['gross_cents'], $c))
            .$row('Coupon discounts', '- '.Money::format($s['discount_cents'], $c))
            .$row('Refunds', '- '.Money::format($s['refund_cents'], $c))
            .$row('Fees (Bookcat and processing)', '- '.Money::format($s['fee_cents'], $c))
            .$row('Minimum charge top-up (minimum '.Money::format($s['minimum_charge_cents'], $c).')', '- '.Money::format($s['topup_cents'], $c))
            .$row('Tax (not calculated yet)', Money::format($s['tax_cents'], $c))
            .$row('Net payable to organizer', Money::format($s['net_cents'], $c), true)
            .'<div style="margin-top:10px;font-size:0.875em;opacity:0.8">'
            .e($s['comp_tickets'].' comp tickets. Eligible for payout from '.$s['eligible_on']->format('M j, Y').'.')
            .'</div>';

        $payout = Payout::where('event_id', $event->id)->first();

        if ($payout) {
            $html .= '<div style="margin-top:6px;font-size:0.875em;font-weight:600">'
                .e('Already paid out on '.$payout->paid_on->format('M j, Y').' ('.(Payout::METHODS[$payout->method] ?? $payout->method).', ref '.$payout->reference.').')
                .'</div>';
        }

        return new HtmlString($html.'</div>');
    }

    /** @return array<int, array{section: string, seats: int, price: float|int|null}> */
    private static function sectionRows(Event $event): array
    {
        return $event->seats()
            ->select('section', DB::raw('count(*) as seat_count'), DB::raw('max(price_cents) as top_price'))
            ->groupBy('section')
            ->orderBy('section')
            ->get()
            ->map(fn ($row): array => [
                'section' => $row->section,
                'seats' => (int) $row->seat_count,
                'price' => $row->top_price === null ? null : $row->top_price / 100,
            ])
            ->all();
    }

    private static function admin(): BusinessAccount
    {
        /** @var BusinessAccount $user */
        $user = Filament::auth()->user();

        return $user;
    }

    private static function can(string $permission): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof BusinessAccount && $user->hasPermission($permission);
    }

    /** Runs a service call and reports the result. Permission failures still surface as a 403. */
    private static function perform(string $successTitle, callable $callback): void
    {
        try {
            $callback();
        } catch (DomainException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title($successTitle)->success()->send();
    }
}