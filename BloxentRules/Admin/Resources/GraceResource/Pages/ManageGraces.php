<?php

namespace Paymenter\Extensions\Others\BloxentRules\Admin\Resources\GraceResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Paymenter\Extensions\Others\BloxentRules\Admin\Resources\GraceResource;
use Paymenter\Extensions\Others\BloxentRules\Patience;

class ManageGraces extends ManageRecords
{
    protected static string $resource = GraceResource::class;

    public function getSubheading(): string
    {
        return 'Everything else is turned off '.Patience::off().' days after its end and deleted after '.Patience::end().'. That stands in the settings of Paymenter.';
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Add one')->mutateDataUsing(GraceResource::clean(...))];
    }
}
