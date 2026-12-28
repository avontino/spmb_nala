<?php

namespace App\Filament\Verifikator\Resources\VerifikasiResource\Pages;

use App\Filament\Verifikator\Resources\VerifikasiResource;
use Filament\Resources\Pages\ListRecords;
use Filament\Actions;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\PendaftaranExport;
use Filament\Notifications\Notification;

class ListVerifikasi extends ListRecords
{
    protected static string $resource = VerifikasiResource::class;

    protected static ?string $title = 'Verifikasi Pendaftaran';

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('refresh')
                ->label('Refresh')
                ->icon('heroicon-o-arrow-path')
                ->action(fn () => $this->redirect($this->getResource()::getUrl('index'))),
            // add export action
            Actions\Action::make('export')
                ->label('Export')
                ->action(function () {
                    @set_time_limit(300);
                    @ini_set('memory_limit', '512M');

                    $fileName = 'pendaftaran_' . now()->format('Y-m-d_His') . '.xlsx';

                    return Excel::download(new PendaftaranExport, $fileName);
                })
                ->icon('heroicon-o-document-arrow-down'),
        ];
    }
}
