<?php

// Add this route to your routes/web.php file

use App\Http\Controllers\CetakBuktiController;
use App\Models\AppSetting;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    $closedDate = AppSetting::getRegisterClosedDate();

    return view('landing', [
        'content' => AppSetting::getLandingContent(),
        'isRegistrationClosed' => AppSetting::isRegistrationClosed(),
        'closedDateFormatted' => $closedDate?->locale('id')->translatedFormat('d F Y \p\u\k\u\l H:i'),
    ]);
})->name('landing');

// Route for downloading exports
Route::middleware(['auth'])->group(function () {
    Route::get('/exports/pendaftaran', function () {
        if (! in_array(auth()->user()->role, ['admin', 'verifikator'], true)) {
            abort(403, 'Unauthorized access');
        }

        @set_time_limit(300);
        @ini_set('memory_limit', '256M');

        $fileName = 'pendaftaran_' . now()->format('Y-m-d_His') . '.xlsx';
        $tmpPath = tempnam(sys_get_temp_dir(), 'spmb_export_') . '.xlsx';
        $export = new \App\Exports\PendaftaranExport();

        $writer = new \OpenSpout\Writer\XLSX\Writer();
        $writer->openToFile($tmpPath);

        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues($export->headings()));

        $export->query()->orderBy('id')->chunk(250, function ($rows) use ($writer, $export) {
            foreach ($rows as $row) {
                $mapped = array_map(function ($value) {
                    if ($value instanceof \DateTimeInterface) {
                        return $value->format('Y-m-d H:i:s');
                    }
                    if (is_bool($value) || is_int($value) || is_float($value) || is_null($value)) {
                        return $value;
                    }
                    return (string) $value;
                }, $export->map($row));

                $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues($mapped));
            }
        });

        $writer->close();

        return response()->download($tmpPath, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ])->deleteFileAfterSend(true);
    })->name('exports.pendaftaran');

    Route::get('/exports/download/{file}', function ($file) {
        $filePath = storage_path('app/public/exports/' . $file);

        if (!file_exists($filePath)) {
            abort(404, 'File not found');
        }

        return response()->download($filePath)->deleteFileAfterSend(true);
    })->name('exports.download');
});

// Route for printing pendaftaran proof
Route::middleware(['auth'])->group(function () {
    Route::get('/cetak-pendaftaran/{record}', function ($record) {
        $pendaftaran = \App\Models\Pendaftaran::findOrFail($record);
        
        // Load relationships
        $pendaftaran->load([
            'user',
            'dataPribadi',
            'dataOrangTua',
            'dataSekolahAsal',
            'latestVerifikasi.verifikator',
        ]);
        
        // Check authorization
        if (auth()->user()->role === 'pendaftar' && $pendaftaran->user_id !== auth()->id()) {
            abort(403, 'Unauthorized access');
        }
        
        // Prepare data for PDF
        $data = [
            'pendaftaran' => $pendaftaran,
            'user' => $pendaftaran->user ?? null,
            'dataPribadi' => $pendaftaran->dataPribadi ?? null,
            'dataOrangTua' => $pendaftaran->dataOrangTua ?? null,
            'dataSekolahAsal' => $pendaftaran->dataSekolahAsal ?? null,
            'tanggal_cetak' => now()->format('d F Y H:i'),
            'foto_base64' => null,
        ];
        
        // Get photo (optional)
        if ($pendaftaran->dataPribadi && $pendaftaran->dataPribadi->pas_foto) {
            $fotoPath = storage_path('app/public/' . $pendaftaran->dataPribadi->pas_foto);
            
            if (file_exists($fotoPath)) {
                try {
                    $imageData = base64_encode(file_get_contents($fotoPath));
                    $imageMime = mime_content_type($fotoPath);
                    $data['foto_base64'] = 'data:' . $imageMime . ';base64,' . $imageData;
                } catch (\Exception $e) {
                    \Log::warning('Photo load failed', ['error' => $e->getMessage()]);
                }
            }
        }
        
        // Generate PDF
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.bukti-pendaftaran', $data);
        $pdf->setPaper('A4', 'portrait');
        
        $filename = 'Bukti-Pendaftaran-' . $pendaftaran->nomor_pendaftaran . '.pdf';
        
        // Log
        \Log::info('PDF Downloaded', [
            'user_id' => auth()->id(),
            'pendaftaran_id' => $pendaftaran->id,
        ]);
        
        return $pdf->stream($filename);
    })->name('cetak-pendaftaran');
});

// Route for downloading panduan (only for "lolos" users)
Route::middleware(['auth'])->group(function () {
    Route::get('/download-panduan-tahap-2', function () {
        // Get user's pendaftaran
        $pendaftaran = \App\Models\Pendaftaran::where('user_id', auth()->id())
            ->with('penerimaan')
            ->first();

        // Validasi: User harus punya pendaftaran
        if (!$pendaftaran) {
            abort(403, 'Anda belum memiliki pendaftaran.');
        }

        // Validasi: Harus ada data penerimaan
        if (!$pendaftaran->penerimaan) {
            abort(403, 'Anda belum memiliki data penerimaan.');
        }

        // Validasi: Pengumuman tahap 1 harus sudah diaktifkan admin
        $dashboardContent = \App\Models\AppSetting::getPendaftarDashboardContent();
        if (empty($dashboardContent['tahap1_result_published'])) {
            abort(403, 'Pengumuman seleksi tahap 1 belum dibuka.');
        }

        // Validasi: Status penerimaan harus "lolos"
        if ($pendaftaran->penerimaan->status !== 'lolos') {
            abort(403, 'Maaf, file panduan hanya dapat diakses oleh peserta yang dinyatakan lolos seleksi tahap 1.');
        }

        // Download file (prioritas file upload dari Admin > fallback ke file lama)
        $uploadedPanduan = $dashboardContent['tahap2_panduan_pdf'] ?? null;
        if (is_array($uploadedPanduan)) {
            $uploadedPanduan = reset($uploadedPanduan) ?: null;
        }

        if (filled($uploadedPanduan) && \Illuminate\Support\Facades\Storage::disk('local')->exists($uploadedPanduan)) {
            $filePath = \Illuminate\Support\Facades\Storage::disk('local')->path($uploadedPanduan);
            $fileName = 'Panduan-Seleksi-Tahap-2-SPMB-SMANTARNALA.pdf';
        } else {
            $fileName = 'PENGUMUMAN_PPDB_SMAN_TARUNA_NALA_JAWA_TIMUR_TAHAP_I_TAHUN_AJARAN_2026_2027_&_LAMPIRAN_DENAH_KEDATANGAN.pdf';
            $filePath = storage_path('app/private/' . $fileName);
        }

        // Validasi: File harus ada
        if (!file_exists($filePath)) {
            abort(404, 'File panduan tidak ditemukan. Silakan hubungi panitia.');
        }

        // Log aktivitas download
        \Log::info('Panduan Downloaded', [
            'user_id' => auth()->id(),
            'pendaftaran_id' => $pendaftaran->id,
            'nomor_pendaftaran' => $pendaftaran->nomor_pendaftaran,
        ]);

        

        return response()->download($filePath, $fileName, [
            'Content-Type' => 'application/pdf',
        ]);
    })->name('download-panduan-tahap-2');

    Route::get('/download-hasil-akhir-seleksi-tahap-2', function () {
        // Get user's pendaftaran
        $pendaftaran = \App\Models\Pendaftaran::where('user_id', auth()->id())
            ->with('penerimaanTahap2')
            ->first();

        // Validasi: User harus punya pendaftaran
        if (!$pendaftaran) {
            abort(403, 'Anda belum memiliki pendaftaran.');
        }

        // Validasi: Harus ada data penerimaan tahap 2
        if (!$pendaftaran->penerimaanTahap2) {
            abort(403, 'Anda belum memiliki data penerimaan tahap 2.');
        }

        // Validasi: Status penerimaan harus "lolos" atau "cadangan"
        if (!in_array($pendaftaran->penerimaanTahap2->status, ['lolos', 'cadangan'])) {
            abort(403, 'Maaf, file panduan hanya dapat diakses oleh peserta yang dinyatakan lolos atau cadangan seleksi tahap 2.');
        }

        // Download file
        $fileName = 'PENGUMUMAN_HASIL_SELEKSI_AKHIR_PPDB_SMAN_TARUNA_NALA_JATIM_TAHUN_AJARAN_2026_2027.pdf';
        // Path file panduan (simpan di storage/app/private)
        // File TIDAK disimpan di public agar tidak bisa diakses langsung
        $filePath = storage_path('app/private/' . $fileName);

        // Validasi: File harus ada
        if (!file_exists($filePath)) {
            abort(404, 'File panduan tidak ditemukan. Silakan hubungi panitia.');
        }

        // Log aktivitas download
        \Log::info('Hasil Akhir Seleksi Tahap 2 Downloaded', [
            'user_id' => auth()->id(),
            'pendaftaran_id' => $pendaftaran->id,
            'nomor_pendaftaran' => $pendaftaran->nomor_pendaftaran,
        ]);

        return response()->download($filePath, $fileName, [
            'Content-Type' => 'application/pdf',
        ]);
    })->name('download-hasil-akhir-seleksi-tahap-2');
});

// Fallback named route for Laravel password reset
Route::get('/password-reset/{token}', function ($token) {
    return redirect()->route('filament.pendaftar.auth.password-reset.reset', [
        'token' => $token,
        'email' => request('email'),
    ]);
})->name('password.reset');