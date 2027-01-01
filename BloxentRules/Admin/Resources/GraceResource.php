<?php

namespace Paymenter\Extensions\Others\BloxentRules\Admin\Resources;

use App\Models\Category;
use App\Models\Product;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Paymenter\Extensions\Others\BloxentRules\Models\Grace;
use Paymenter\Extensions\Others\BloxentRules\Patience;

class GraceResource extends Resource
{
    protected static ?string $model = Grace::class;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-hourglass-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Rules';

    protected static ?string $navigationLabel = 'Days of grace';

    protected static ?string $modelLabel = 'days of grace';

    protected static ?string $pluralModelLabel = 'days of grace';

    protected static ?string $slug = 'bloxent-rules-grace';

    protected static ?int $navigationSort = 2;

    public static function clean(array $data): array
    {
        $product = ($data['for'] ?? '') === 'product';

        return ['product_id' => $product ? $data['product_id'] : null, 'category_id' => $product ? null : $data['category_id'], 'off' => $data['off'] ?? null, 'end' => $data['end'] ?? null];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            Select::make('for')->label('For')->options(['product' => 'One product', 'category' => 'A whole category'])->required()->default('product')->selectablePlaceholder(false)->live()->afterStateHydrated(fn (Select $component, ?Grace $record) => $record && $component->state($record->product_id ? 'product' : 'category')),
            Select::make('product_id')->label('Product')->options(fn (): array => Product::orderBy('name')->pluck('name', 'id')->all())->searchable()->required()->live()->unique(ignoreRecord: true)->visible(fn (Get $get): bool => $get('for') === 'product'),
            Select::make('category_id')->label('Category')->options(fn (): array => Category::orderBy('name')->pluck('name', 'id')->all())->searchable()->required()->live()->unique(ignoreRecord: true)->visible(fn (Get $get): bool => $get('for') === 'category')->helperText('With everything below it. A product with its own days keeps them.'),
            TextInput::make('off')->label('Turned off after so many days')->integer()->minValue(0)->maxValue(365)->requiredWithout('end')->live(onBlur: true)->placeholder((string) Patience::off())
                ->helperText(function (Get $get): ?string {
                    $off = $get('off');
                    if (! is_numeric($off) || $off >= Patience::off() || ! ($get('product_id') || $get('category_id'))) {
                        return 'Counted from the day it was paid until.';
                    }
                    $many = Patience::many($get('for') === 'product' ? (int) $get('product_id') : null, $get('for') === 'product' ? null : (int) $get('category_id'), max(0, (int) $off));

                    return $many ? "Within an hour $many services will be turned off by this." : 'Nothing is turned off by this right now.';
                }),
            TextInput::make('end')->label('Deleted after so many days')->integer()->minValue(fn (Get $get): int => (is_numeric($get('off')) ? (int) $get('off') : Patience::off()) + 2)->maxValue(3650)->placeholder((string) Patience::end())->helperText('The server and its files are gone then. It is off for two days at least before that.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        $days = fn (?int $own, int $all): string => $own === null ? "$all days, as everywhere" : ($own === 1 ? '1 day' : "$own days");

        return $table->defaultSort('id')->modifyQueryUsing(fn ($query) => $query->with(['product', 'category']))
            ->emptyStateHeading('Everything has the same days')->emptyStateDescription('Give a product or a category its own.')
            ->columns([
                TextColumn::make('name')->label('For')->state(fn (Grace $record): string => $record->product?->name ?? $record->category?->name ?? '')->description(fn (Grace $record): string => $record->product_id ? 'Product' : 'Category')->wrap(),
                TextColumn::make('off')->label('Turned off after')->state(fn (Grace $record): string => $days($record->off, Patience::off())),
                TextColumn::make('end')->label('Deleted after')->state(fn (Grace $record): string => $days($record->end, Patience::end())),
            ])
            ->recordActions([EditAction::make()->mutateDataUsing(self::clean(...)), DeleteAction::make()->modalDescription('It then has the same days as everything else.')]);
    }

    public static function getPages(): array
    {
        return ['index' => GraceResource\Pages\ManageGraces::route('/')];
    }
}
