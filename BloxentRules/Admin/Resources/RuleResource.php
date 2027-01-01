<?php

namespace Paymenter\Extensions\Others\BloxentRules\Admin\Resources;

use App\Models\Currency;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Paymenter\Extensions\Others\BloxentRules\Facts;
use Paymenter\Extensions\Others\BloxentRules\Models\Rule;
use Paymenter\Extensions\Others\BloxentRules\Runner;
use Paymenter\Extensions\Others\BloxentRules\Web;

class RuleResource extends Resource
{
    private const array HOWS = ['is' => 'is', 'not' => 'is not', 'has' => 'contains', 'hasnt' => 'does not contain', 'least' => 'is at least', 'most' => 'is at most'];

    protected static ?string $model = Rule::class;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-git-branch-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Rules';

    protected static ?string $modelLabel = 'rule';

    protected static ?string $slug = 'bloxent-rules';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        $is = fn (string ...$some): \Closure => fn (Get $get): bool => in_array($get('do'), $some, true);
        $about = fn (Get $get): string => Facts::EVENTS[$get('../../event')] ?? '';
        $ticket = fn (Get $get): bool => str_starts_with((string) $get('../../event'), 'ticket');
        $credit = fn (): bool => (bool) auth()->user()?->hasPermission('admin.credits.update');
        $notes = fn (): bool => (bool) auth()->user()?->hasPermission('admin.adjustment_notes.create');
        $team = fn (): array => User::whereNotNull('role_id')->get()->pluck('name', 'id')->all();

        return $schema->columns(1)->components([
            TextInput::make('name')->label('Name, only for you')->required()->maxLength(120),
            Section::make('When')->columns(2)->schema([
                Select::make('event')->label('This happens')->options(Facts::NAMES)->required()->live(),
                TextInput::make('days')->label('How many days')->integer()->minValue(fn (Get $get): int => $get('event') === 'service_age' ? 1 : 0)->maxValue(3650)->default(3)->required()->visible(fn (Get $get): bool => in_array($get('event'), Facts::DAYS, true)),
                Toggle::make('repeats')->label('And again')->live()->dehydrated(false)->inline(false)->afterStateHydrated(fn (Toggle $component, ?Rule $record) => $component->state((bool) $record?->every))->afterStateUpdated(fn (bool $state, Set $set) => $set('every', $state ? 7 : 0))->visible($again = fn (Get $get): bool => in_array($get('event'), Facts::AGAIN, true)),
                TextInput::make('every')->label('Every so many days')->integer()->minValue(fn (Get $get): int => $get('repeats') ? 1 : 0)->maxValue(3650)->default(0)->required()->dehydratedWhenHidden()->visible($more = fn (Get $get): bool => $again($get) && $get('repeats')),
                TextInput::make('times')->label('How often in all')->integer()->minValue(2)->maxValue(100)->default(3)->required()->visible($more),
                TextInput::make('wait')->label('Then wait so many minutes')->integer()->minValue(0)->maxValue(525600)->default(0)->required()->helperText('The conditions are looked at after the wait. So "a new bill, 1440 minutes, state is pending" means: still open after a day.'),
            ]),
            Section::make('If')->description('Leave it empty, and it is always so.')->schema([
                Repeater::make('ifs')->hiddenLabel()->columns(3)->default([])->addActionLabel('One more condition')->maxItems(12)->reorderable(false)->schema([
                    Select::make('what')->label('What')->options(Facts::FIELDS)->required(),
                    Select::make('how')->label('How')->options(self::HOWS)->required()->live(),
                    TextInput::make('value')->label('Value')->required()->maxLength(500)->rule(fn (Get $get): ?string => in_array($get('how'), ['least', 'most'], true) ? 'numeric' : null)->helperText('Commas between several: one is enough.'),
                ]),
                Toggle::make('all')->label('All of them must hold')->default(true)->helperText('Off: one is enough.'),
            ]),
            Section::make('Then')->description(new HtmlString('In titles and texts these are filled in: '.implode(' ', array_map(fn (string $one): string => '<code>{'.$one.'}</code>', Facts::PLACES)).'. Texts may use Markdown.'))->schema([
                Repeater::make('thens')->hiddenLabel()->columns(2)->minItems(1)->maxItems(8)->defaultItems(1)->addActionLabel('And also')->itemLabel(fn (array $state): ?string => Runner::THENS[$state['do'] ?? ''] ?? null)->schema([
                    Select::make('do')->label('Do this')->required()->live()->columnSpanFull()->options(fn (Get $get): array => array_filter(Runner::THENS, fn (string $key): bool => match ($key) {
                        'ticket', 'answer' => $ticket($get),
                        'credit' => $credit(),
                        'again' => in_array($get('../../event'), ['bill_late', 'bill_soon'], true),
                        'late' => $notes() && $get('../../event') === 'bill_late',
                        'hold' => ! in_array($about($get), [User::class, ''], true),
                        default => true,
                    }, ARRAY_FILTER_USE_KEY))->helperText(fn (Get $get): ?string => match ($get('do')) {
                        'letter' => 'Customers can turn these letters off in their account. For news and offers many countries want a yes first.',
                        'credit' => 'Every customer gets it once for each time this happens. Think about whether somebody could make it happen on purpose.',
                        'again' => 'With credit first, if there is enough, then with the card or account the customer has saved. Never twice in twelve hours.',
                        'late' => 'It becomes a debit note beside the bill, which you can take back in Paymenter. What you may ask for, and whether a letter has to come first, depends on your country.',
                        'hold' => 'For single products there is also the page Days of grace.',
                        default => null,
                    }),
                    TextInput::make('to')->label('To')->visible($is('team'))->required()->maxLength(500)->placeholder('team@example.com')->helperText('Commas between several.')->columnSpanFull(),
                    TextInput::make('title')->label(fn (Get $get): string => $get('do') === 'late' ? 'What stands on the bill' : 'Title')->visible($is('letter', 'team', 'late'))->required()->maxLength(200)->columnSpanFull(),
                    Textarea::make('text')->label('Text')->visible($is('letter', 'team', 'answer'))->required()->rows(6)->maxLength(10000)->columnSpanFull(),
                    Select::make('member')->label(fn (Get $get): string => $get('do') === 'answer' ? 'In the name of' : 'Give it to')->visible($is('ticket', 'answer'))->required($is('answer'))->options($team)->searchable(),
                    Select::make('priority')->label('Priority')->visible($is('ticket'))->options(['low' => 'Low', 'medium' => 'Medium', 'high' => 'High']),
                    Select::make('department')->label('Department')->visible($is('ticket'))->options(fn (): array => ($all = array_values((array) config('settings.ticket_departments'))) ? array_combine($all, $all) : []),
                    Select::make('status')->label('State')->visible($is('ticket'))->options(['open' => 'Open', 'replied' => 'Replied', 'closed' => 'Closed']),
                    TextInput::make('part')->label('Percent of what is open')->visible($is('late'))->required()->numeric()->minValue(0)->maxValue(100)->default(0)->helperText('Without the charges that are on it already.'),
                    TextInput::make('top')->label('Never more than so many percent of the bill')->visible($is('late'))->required()->numeric()->minValue(0.1)->maxValue(100)->default(10)->helperText('All charges together.'),
                    TextInput::make('amount')->label(fn (Get $get): string => $get('do') === 'late' ? 'And always so much' : 'How much')->visible($is('credit', 'late'))->required()->numeric()->default(0)->minValue(fn (Get $get): float => $get('do') === 'late' ? 0 : 0.01)->maxValue(10000),
                    Select::make('currency')->label('Money')->visible($is('credit', 'late'))->required()->options(fn (): array => Currency::pluck('name', 'code')->all())->default(fn (): ?string => config('settings.default_currency')),
                    TextInput::make('days')->label('How many days')->visible($is('hold'))->required()->integer()->minValue(1)->maxValue(30)->default(3),
                    TextInput::make('url')->label('Address')->visible($is('post'))->required()->maxLength(1000)->placeholder('https://')->columnSpanFull()->rule(fn (): \Closure => function (string $name, mixed $value, \Closure $fail): void {
                        Web::address((string) $value) || $fail('This address is not reachable from outside, or has no https.');
                    }),
                    TextInput::make('secret')->label('Key to sign with')->visible($is('post'))->required()->password()->revealable()->minLength(24)->maxLength(200)->default(fn (): string => Str::random(40))->helperText('Put the same one into the other program. It then knows that a message is really from you.')->columnSpanFull(),
                    Toggle::make('who')->label('With name, e-mail and texts of the customer')->visible($is('post'))->default(false)->helperText('Only if the other program needs it.')->columnSpanFull(),
                ]),
            ]),
            Toggle::make('is_active')->label('Turned on')->default(false)->helperText('It only sees what happens from now on.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id')->modifyQueryUsing(fn ($query) => $query->withCount(['runs as good' => fn ($some) => $some->where('state', 'done'), 'runs as bad' => fn ($some) => $some->where('state', 'failed')]))
            ->emptyStateHeading('No rules yet')->emptyStateDescription('Begin with an example, or write your own.')
            ->columns([
                TextColumn::make('name')->label('Name')->searchable()->wrap(),
                TextColumn::make('event')->label('When')->formatStateUsing(fn (Rule $record): string => Facts::NAMES[$record->event] ?? $record->event)->description(fn (Rule $record): ?string => implode(', ', array_filter([in_array($record->event, Facts::DAYS, true) ? "$record->days days" : null, $record->every ? "$record->times times, every $record->every days" : null, $record->wait ? "then $record->wait minutes" : null])) ?: null),
                TextColumn::make('does')->label('Then')->state(fn (Rule $record): string => implode(', ', array_map(fn (array $one): string => Runner::THENS[$one['do'] ?? ''] ?? '', $record->thens)))->wrap(),
                TextColumn::make('good')->label('Done')->description(fn (Rule $record): ?string => $record->bad ? "$record->bad did not work" : null),
                ToggleColumn::make('is_active')->label('On')->disabled(fn (Rule $record): bool => ! auth()->user()?->can('update', $record)),
            ])
            ->recordActions([
                Action::make('try')->label('Try it')->modalHeading('What would happen')->modalSubmitAction(false)->modalCancelActionLabel('Close')->modalWidth(Width::Large)
                    ->modalDescription(function (Rule $record): HtmlString {
                        $it = Runner::dry($record);
                        $say = $it['about'] === null ? 'There is nothing yet to try it with.' : ($it['fits'] ? 'With the newest that fits ('.e($it['about']).'):<br>'.implode('<br>', array_map(e(...), $it['said'])) : 'None of the newest hundred fits the conditions. The newest one is '.e($it['about']).'.');

                        return new HtmlString("$say<br><br>Nothing was sent or changed.");
                    }),
                EditAction::make()->slideOver(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => RuleResource\Pages\ManageRules::route('/')];
    }
}
