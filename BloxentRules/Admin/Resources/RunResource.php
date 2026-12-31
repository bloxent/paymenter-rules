<?php

namespace Paymenter\Extensions\Others\BloxentRules\Admin\Resources;

use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Paymenter\Extensions\Others\BloxentRules\Facts;
use Paymenter\Extensions\Others\BloxentRules\Models\Run;

class RunResource extends Resource
{
    private const array STATES = ['waiting' => 'Waits', 'running' => 'Works', 'done' => 'Done', 'left' => 'Left out', 'failed' => 'Did not work'];

    protected static ?string $model = Run::class;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-history-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Rules';

    protected static ?string $modelLabel = 'note';

    protected static ?string $navigationLabel = 'What they did';

    protected static ?string $pluralModelLabel = 'what they did';

    protected static ?string $slug = 'bloxent-rules-done';

    protected static ?int $navigationSort = 2;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->modifyQueryUsing(fn ($query) => $query->with(['rule', 'user']))->emptyStateHeading('Nothing yet')
            ->columns([
                TextColumn::make('due_at')->label('When')->dateTime()->sortable(),
                TextColumn::make('rule.name')->label('Rule')->wrap()->description(fn (Run $record): string => (Facts::NAMES[$record->rule->event] ?? '').' ('.$record->subject.')'),
                TextColumn::make('user.email')->label('Customer')->searchable()->placeholder('Deleted'),
                TextColumn::make('state')->label('State')->formatStateUsing(fn (string $state): string => self::STATES[$state] ?? $state),
                TextColumn::make('said')->label('What')->listWithLineBreaks()->wrap()->placeholder('Not kept'),
            ])
            ->filters([SelectFilter::make('state')->label('State')->options(self::STATES), SelectFilter::make('rule_id')->label('Rule')->relationship('rule', 'name')])
            ->recordActions([Action::make('stop')->label('Do not do it')->color('gray')->authorize('update')->visible(fn (Run $record): bool => $record->state === 'waiting')->action(fn (Run $record) => Run::whereKey($record->id)->where('state', 'waiting')->update(['state' => 'left', 'said' => json_encode(['Stopped by hand.'])]))]);
    }

    public static function getPages(): array
    {
        return ['index' => RunResource\Pages\ManageRuns::route('/')];
    }
}
