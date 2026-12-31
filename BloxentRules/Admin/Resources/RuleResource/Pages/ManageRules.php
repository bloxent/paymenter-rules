<?php

namespace Paymenter\Extensions\Others\BloxentRules\Admin\Resources\RuleResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Paymenter\Extensions\Others\BloxentRules\Admin\Resources\RuleResource;
use Paymenter\Extensions\Others\BloxentRules\Examples;
use Paymenter\Extensions\Others\BloxentRules\Models\Rule;

class ManageRules extends ManageRecords
{
    protected static string $resource = RuleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('example')->label('Begin with an example')->color('gray')->visible(fn (): bool => (bool) auth()->user()?->hasPermission('admin.bxrules.update'))
                ->modalDescription('It is put in the list turned off. Change it as you like, try it, and turn it on.')
                ->schema([Select::make('which')->label('Which one')->options(Examples::NAMES)->required()])
                ->action(function (array $data): void {
                    Rule::create(Examples::get($data['which'], (string) auth()->user()->email));
                    Notification::make()->title('It is in the list now')->success()->send();
                }),
            CreateAction::make()->slideOver(),
        ];
    }
}
