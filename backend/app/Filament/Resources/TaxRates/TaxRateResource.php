<?php

namespace App\Filament\Resources\TaxRates;

use App\Filament\Resources\TaxRates\Pages\ManageTaxRates;
use App\Models\BusinessAccount;
use App\Models\TaxRate;
use BackedEnum;
use Closure;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class TaxRateResource extends Resource
{
    protected static ?string $model = TaxRate::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?string $navigationLabel = 'Tax rates';

    protected static ?string $modelLabel = 'tax rate';

    protected static ?int $navigationSort = 90;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('country')
                ->options(['CA' => 'Canada', 'US' => 'United States'])
                ->required()
                ->live()
                ->disabled(fn (string $operation): bool => $operation === 'edit'),
            TextInput::make('region')
                ->label('Province or state code')
                ->helperText('Two letters, for example ON, QC, NY or CA.')
                ->required()
                ->maxLength(64)
                ->disabled(fn (string $operation): bool => $operation === 'edit')
                ->dehydrateStateUsing(fn (mixed $state, Get $get): string => TaxRate::normalizeRegion((string) $get('country'), (string) $state))
                ->rule(fn (Get $get, ?Model $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                    $region = TaxRate::normalizeRegion((string) $get('country'), (string) $value);

                    $exists = TaxRate::where('country', $get('country'))
                        ->where('region', $region)
                        ->when($record, fn ($query) => $query->whereKeyNot($record->getKey()))
                        ->exists();

                    if ($exists) {
                        $fail('There is already a rate for that province or state.');
                    }
                }),
            TextInput::make('label')
                ->label('Name shown to buyers')
                ->helperText('For example HST, GST + QST or Sales tax.')
                ->required()
                ->maxLength(40),
            TextInput::make('rate_ppm')
                ->label('Total rate (%)')
                ->helperText('The combined rate charged on the ticket price, for example 13 or 14.975.')
                ->numeric()
                ->minValue(0)
                ->maxValue(30)
                ->step(0.001)
                ->required()
                ->formatStateUsing(fn (mixed $state): mixed => $state === null ? null : $state / 10000)
                ->dehydrateStateUsing(fn (mixed $state): int => (int) round(((float) $state) * 10000)),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('country')
            ->paginated(false)
            ->columns([
                TextColumn::make('country')->sortable(),
                TextColumn::make('region')->sortable()->searchable(),
                TextColumn::make('label')->label('Name'),
                TextColumn::make('rate_ppm')
                    ->label('Rate')
                    ->formatStateUsing(fn (mixed $state): string => rtrim(rtrim(number_format(((int) $state) / 10000, 3, '.', ''), '0'), '.').'%'),
                TextColumn::make('updated_at')->label('Last changed')->since(),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageTaxRates::route('/'),
        ];
    }

    private static function allowed(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof BusinessAccount && $user->hasPermission('override_financial_terms');
    }

    public static function canViewAny(): bool
    {
        return self::allowed();
    }

    public static function canCreate(): bool
    {
        return self::allowed();
    }

    public static function canEdit(Model $record): bool
    {
        return self::allowed();
    }

    // Deleting a rate would stop sales for every event in that province or state, so it is not offered.
    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }
}