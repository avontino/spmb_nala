<?php

namespace App\Imports;

use App\Models\Penerimaan;
use App\Models\Pendaftaran;
use App\Models\ImportLog;
use App\Models\User;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithValidation;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Events\AfterImport;
use Maatwebsite\Excel\Events\ImportFailed;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Collection;
use Filament\Notifications\Notification;

class PenerimaanImport implements ToCollection, WithHeadingRow, WithValidation, WithChunkReading, WithEvents, ShouldQueue, SkipsEmptyRows
{
    public int $inserted = 0;
    public int $failed = 0;
    public string $importId;
    public int $userId;

    public function __construct(string $importId, int $userId)
    {
        $this->importId = $importId;
        $this->userId = $userId;
    }

    public function collection(Collection $rows)
    {
        // Cari atau buat import log
        $importLog = ImportLog::firstOrCreate(
            ['import_id' => $this->importId],
            [
                'user_id' => $this->userId,
                'type' => 'penerimaan',
                'status' => 'processing',
            ]
        );

        foreach ($rows as $row) {
            $row['user_id'] = $this->userId;
            $result = $this->processRow($row);

            // Update progress di database
            $importLog->incrementProcessed();
            if ($result) {
                $importLog->incrementInserted();
                $this->inserted++;
            } else {
                $importLog->incrementFailed();
                $this->failed++;
            }
        }
    }

    public function chunkSize(): int
    {
        return 100;
    }

    public function prepareForValidation($data, $index)
    {
        if (isset($data['nomor_pendaftaran'])) {
            $data['nomor_pendaftaran'] = trim((string) $data['nomor_pendaftaran']);
        }
        if (isset($data['nama'])) {
            $data['nama'] = trim((string) $data['nama']);
        }
        if (isset($data['nisn'])) {
            $data['nisn'] = trim((string) $data['nisn']);
        }
        if (isset($data['status'])) {
            $normalized = strtolower(trim((string) $data['status']));
            $normalized = preg_replace('/\s+/', '_', $normalized);
            $data['status'] = $normalized;
        }

        return $data;
    }

    private function processRow($row)
    {
        $nomorPendaftaran = trim((string) ($row['nomor_pendaftaran'] ?? ''));
        if ($nomorPendaftaran === '') {
            return false;
        }

        $pendaftaran = Pendaftaran::with(['dataPribadi', 'user'])
            ->where('nomor_pendaftaran', $nomorPendaftaran)
            ->first();

        if (!$pendaftaran) {
            return false;
        }

        $excelNama = strtolower(preg_replace('/\s+/', ' ', trim((string) ($row['nama'] ?? ''))));
        $namaPribadi = strtolower(preg_replace('/\s+/', ' ', trim((string) ($pendaftaran->dataPribadi?->nama_lengkap ?? ''))));
        $namaUser = strtolower(preg_replace('/\s+/', ' ', trim((string) ($pendaftaran->user?->name ?? ''))));

        if ($excelNama !== '' && ($namaPribadi !== '' || $namaUser !== '')) {
            $matchesPribadi = $namaPribadi !== '' && $excelNama === $namaPribadi;
            $matchesUser = $namaUser !== '' && $excelNama === $namaUser;

            if (! $matchesPribadi && ! $matchesUser) {
                return false;
            }
        }

        $excelNisn = trim((string) ($row['nisn'] ?? ''));
        $dbNisn = trim((string) ($pendaftaran->user?->nisn ?? ''));
        if ($dbNisn !== '' && $excelNisn !== '' && $excelNisn !== $dbNisn) {
            return false;
        }

        $payload = [
            'pendaftaran_id' => $pendaftaran->id,
            'status' => $row['status'] ?? 'lolos',
            'nomor_va' => filled($row['nomor_va'] ?? null) ? trim((string) $row['nomor_va']) : null,
            'sesi' => filled($row['sesi'] ?? null) ? trim((string) $row['sesi']) : null,
            'last_update_by' => $row['user_id'],
        ];

        // Hanya isi/timpa sesi_interview jika kolom tersebut diisi di Excel
        if (array_key_exists('sesi_interview', $row->toArray()) && filled($row['sesi_interview'])) {
            $payload['sesi_interview'] = trim((string) $row['sesi_interview']);
        }

        $existingPenerimaan = Penerimaan::where('nomor_pendaftaran', $nomorPendaftaran)->first();
        if ($existingPenerimaan) {
            $existingPenerimaan->update($payload);
        } else {
            $payload['nomor_pendaftaran'] = $nomorPendaftaran;
            $payload['sesi_interview'] = $payload['sesi_interview'] ?? null;
            Penerimaan::create($payload);
        }

        return true;
    }

    public function rules(): array
    {
        return [
            'nomor_pendaftaran' => 'required',
            'nama' => 'required',
            'nisn' => 'required',
            'status' => 'required|in:lolos,tidak_lolos',
            'nomor_va' => 'nullable',
            'sesi' => 'nullable',
            'sesi_interview' => 'nullable',
        ];
    }

    public function customValidationMessages()
    {
        return [
            'nomor_pendaftaran.required' => 'Nomor pendaftaran wajib diisi',
            'status.required' => 'Status wajib diisi',
            'status.in' => 'Status harus salah satu dari: lolos, tidak_lolos',
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterImport::class => function (AfterImport $event) {
                // Import selesai, update status dan kirim notifikasi
                $importLog = ImportLog::where('import_id', $this->importId)->first();

                if ($importLog) {
                    $importLog->update(['status' => 'completed']);

                    // Kirim notifikasi ke user
                    $user = User::find($this->userId);
                    if ($user) {
                        Notification::make()
                            ->title('Import Excel Selesai')
                            ->body("Berhasil diinsert: {$importLog->inserted_rows}, Gagal: {$importLog->failed_rows}")
                            ->success()
                            ->actions([
                                \Filament\Notifications\Actions\Action::make('view')
                                    ->button()
                                    ->label('Lihat Data Penerimaan')
                                    ->url('/admin/penerimaans', shouldOpenInNewTab: false)
                                    ->close()
                                    ->markAsRead(),
                            ])
                            ->sendToDatabase($user);
                    }
                }
            },

            ImportFailed::class => function (ImportFailed $event) {
                // Import gagal, update status dan kirim notifikasi error
                $importLog = ImportLog::where('import_id', $this->importId)->first();

                if ($importLog) {
                    $importLog->update([
                        'status' => 'failed',
                        'error_message' => $event->getException()->getMessage(),
                    ]);

                    // Kirim notifikasi error ke user
                    $user = User::find($this->userId);
                    if ($user) {
                        Notification::make()
                            ->title('Import Excel Gagal')
                            ->body($event->getException()->getMessage())
                            ->danger()
                            ->sendToDatabase($user);
                    }
                }
            },
        ];
    }
}
