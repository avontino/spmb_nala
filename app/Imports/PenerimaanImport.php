<?php

namespace App\Imports;

use App\Models\Penerimaan;
use App\Models\Pendaftaran;
use App\Models\ImportLog;
use App\Models\User;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithValidation;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Events\AfterImport;
use Maatwebsite\Excel\Events\ImportFailed;
use Illuminate\Support\Collection;
use Filament\Notifications\Notification;

class PenerimaanImport implements ToCollection, WithHeadingRow, WithValidation, WithEvents, SkipsEmptyRows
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
        $importLog = ImportLog::firstOrCreate(
            ['import_id' => $this->importId],
            [
                'user_id' => $this->userId,
                'type' => 'penerimaan',
                'status' => 'processing',
                'total_rows' => $rows->count(),
            ]
        );

        // Ambil semua nomor pendaftaran sekaligus agar hanya 1x query (bukan ribuan query)
        $nomorList = $rows
            ->map(fn ($row) => trim((string) ($row['nomor_pendaftaran'] ?? '')))
            ->filter(fn ($v) => $v !== '')
            ->unique()
            ->values()
            ->all();

        $pendaftaranMap = Pendaftaran::with([
            'dataPribadi:id,pendaftaran_id,nama_lengkap',
            'user:id,name,nisn',
        ])
            ->whereIn('nomor_pendaftaran', $nomorList)
            ->get()
            ->keyBy('nomor_pendaftaran');

        $existingInterviewMap = Penerimaan::whereIn('nomor_pendaftaran', $nomorList)
            ->pluck('sesi_interview', 'nomor_pendaftaran');

        $now = now();
        $upsertRows = [];

        foreach ($rows as $row) {
            $nomorPendaftaran = trim((string) ($row['nomor_pendaftaran'] ?? ''));
            if ($nomorPendaftaran === '') {
                $this->failed++;
                continue;
            }

            $pendaftaran = $pendaftaranMap->get($nomorPendaftaran);
            if (! $pendaftaran) {
                $this->failed++;
                continue;
            }

            $excelNama = strtolower(preg_replace('/\s+/', ' ', trim((string) ($row['nama'] ?? ''))));
            $namaPribadi = strtolower(preg_replace('/\s+/', ' ', trim((string) ($pendaftaran->dataPribadi?->nama_lengkap ?? ''))));
            $namaUser = strtolower(preg_replace('/\s+/', ' ', trim((string) ($pendaftaran->user?->name ?? ''))));

            if ($excelNama !== '' && ($namaPribadi !== '' || $namaUser !== '')) {
                $matchesPribadi = $namaPribadi !== '' && $excelNama === $namaPribadi;
                $matchesUser = $namaUser !== '' && $excelNama === $namaUser;

                if (! $matchesPribadi && ! $matchesUser) {
                    $this->failed++;
                    continue;
                }
            }

            $excelNisn = trim((string) ($row['nisn'] ?? ''));
            $dbNisn = trim((string) ($pendaftaran->user?->nisn ?? ''));
            if ($dbNisn !== '' && $excelNisn !== '' && $excelNisn !== $dbNisn) {
                $this->failed++;
                continue;
            }

            $vaRaw = trim((string) ($row['nomor_va'] ?? ''));
            $sesiRaw = trim((string) ($row['sesi'] ?? ''));
            $rowArray = $row instanceof Collection ? $row->toArray() : (array) $row;

            $sesiInterview = $existingInterviewMap->get($nomorPendaftaran);
            if (array_key_exists('sesi_interview', $rowArray) && filled($rowArray['sesi_interview']) && trim((string) $rowArray['sesi_interview']) !== '-') {
                $sesiInterview = trim((string) $rowArray['sesi_interview']);
            }

            $upsertRows[$nomorPendaftaran] = [
                'nomor_pendaftaran' => $nomorPendaftaran,
                'pendaftaran_id' => $pendaftaran->id,
                'status' => $row['status'] ?? 'lolos',
                'nomor_va' => ($vaRaw !== '' && $vaRaw !== '-') ? $vaRaw : null,
                'sesi' => ($sesiRaw !== '' && $sesiRaw !== '-') ? $sesiRaw : null,
                'sesi_interview' => $sesiInterview,
                'last_update_by' => $this->userId,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $this->inserted++;
        }

        // Simpan secara massal per 500 baris (jauh lebih cepat & anti-timeout)
        foreach (array_chunk(array_values($upsertRows), 500) as $batch) {
            Penerimaan::upsert(
                $batch,
                ['nomor_pendaftaran'],
                ['pendaftaran_id', 'status', 'nomor_va', 'sesi', 'sesi_interview', 'last_update_by', 'updated_at']
            );
        }

        $importLog->update([
            'processed_rows' => $this->inserted + $this->failed,
            'inserted_rows' => $this->inserted,
            'failed_rows' => $this->failed,
        ]);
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
