<?php

namespace Paymenter\Extensions\Others\BloxentRules\Admin\Resources;

use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Paymenter\Extensions\Others\BloxentRules\Facts;
use Paymenter\Extensions\Others\BloxentRules\Models\Post;

class PostResource extends Resource
{
    private const array STATES = ['waiting' => 'Waits', 'sending' => 'On its way', 'done' => 'Arrived', 'failed' => 'Given up'];

    protected static ?string $model = Post::class;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-send-plane-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Rules';

    protected static ?string $modelLabel = 'message';

    protected static ?string $navigationLabel = 'Messages to programs';

    protected static ?string $pluralModelLabel = 'messages to programs';

    protected static ?string $slug = 'bloxent-rules-posts';

    protected static ?int $navigationSort = 3;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->modifyQueryUsing(fn ($query) => $query->with('rule'))->emptyStateHeading('Nothing yet')->emptyStateDescription('Messages are kept for 30 days.')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime()->sortable(),
                TextColumn::make('rule.name')->label('Rule')->placeholder('Deleted')->wrap()->description(fn (Post $record): ?string => $record->rule ? Facts::NAMES[$record->rule->event] ?? null : null),
                TextColumn::make('to')->label('To')->state(fn (Post $record): string => (string) parse_url($record->url, PHP_URL_HOST)),
                TextColumn::make('state')->label('State')->formatStateUsing(fn (string $state): string => self::STATES[$state] ?? $state)->description(fn (Post $record): ?string => $record->error),
                TextColumn::make('tries')->label('Tries')->description(fn (Post $record): ?string => $record->state === 'waiting' && $record->tries ? 'Again '.$record->next_at->diffForHumans() : null),
            ])
            ->filters([SelectFilter::make('state')->label('State')->options(self::STATES)])
            ->recordActions([Action::make('again')->label('Send again')->authorize('update')->visible(fn (Post $record): bool => in_array($record->state, ['failed', 'done'], true))->action(fn (Post $record) => $record->update(['state' => 'waiting', 'tries' => 0, 'next_at' => now()]))]);
    }

    public static function getPages(): array
    {
        return ['index' => PostResource\Pages\ManagePosts::route('/')];
    }
}
