<?php

namespace App\Livewire;

use App\Enums\UserRole;
use App\Models\Peringatan;
use App\Models\Tiket as TiketModel;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('Tiket FiberWatch')]
class Tiket extends Component
{
    public ?int $peringatanId = null;

    public ?int $teknisiId = null;

    /** @var array<int, int|null> pilihan teknisi per tiket untuk penugasan */
    public array $pilihanTeknisi = [];

    public ?string $pesan = null;

    public function buatTiket(): void
    {
        $this->pastikanAdmin();
        $this->validate([
            'peringatanId' => ['required', 'exists:peringatan,id'],
            'teknisiId' => ['nullable', 'exists:users,id'],
        ]);

        $peringatan = Peringatan::findOrFail($this->peringatanId);
        $nomor = (int) substr((string) TiketModel::max('kode'), 4) + 1;

        TiketModel::create([
            'kode' => 'TKT-' . str_pad((string) $nomor, 3, '0', STR_PAD_LEFT),
            'ont_id' => $peringatan->ont_id,
            'peringatan_id' => $peringatan->id,
            'teknisi_id' => $this->teknisiId,
            'masalah' => $peringatan->pesan,
            'status' => $this->teknisiId ? 'ditugaskan' : 'baru',
            'ditugaskan_pada' => $this->teknisiId ? now() : null,
        ]);

        $this->reset(['peringatanId', 'teknisiId']);
        $this->pesan = 'Tiket baru dibuat dari peringatan.';
    }

    public function tugaskan(int $tiketId): void
    {
        $this->pastikanAdmin();
        $teknisiId = $this->pilihanTeknisi[$tiketId] ?? null;

        if (! $teknisiId) {
            $this->addError("pilihanTeknisi.{$tiketId}", 'Pilih teknisi terlebih dahulu.');

            return;
        }

        TiketModel::findOrFail($tiketId)->update([
            'teknisi_id' => $teknisiId,
            'status' => 'ditugaskan',
            'ditugaskan_pada' => now(),
        ]);
        $this->pesan = 'Tiket ditugaskan ke teknisi.';
    }

    public function kerjakan(int $tiketId): void
    {
        $tiket = TiketModel::findOrFail($tiketId);
        $this->pastikanBolehUbah($tiket);
        abort_unless($tiket->status === 'ditugaskan', 422);

        $tiket->update(['status' => 'dikerjakan', 'dikerjakan_pada' => now()]);
        $this->pesan = 'Tiket mulai dikerjakan.';
    }

    public function selesaikan(int $tiketId): void
    {
        $tiket = TiketModel::findOrFail($tiketId);
        $this->pastikanBolehUbah($tiket);
        abort_unless($tiket->status === 'dikerjakan', 422);

        $tiket->update(['status' => 'selesai', 'selesai_pada' => now()]);
        $tiket->peringatan?->update(['status' => 'selesai', 'diselesaikan_pada' => now()]);
        $this->pesan = 'Tiket selesai. MTTR diperbarui.';
    }

    public function render()
    {
        /** @var User|null $user */
        $user = Auth::user();

        $daftarTiket = TiketModel::with(['ont.titikJaringan', 'teknisi'])
            ->when($user?->isTeknisi(), fn($q) => $q->where('teknisi_id', $user->id))
            ->orderByDesc('created_at')
            ->get();

        $selesai = $daftarTiket->where('status', 'selesai')->filter(fn($t) => $t->selesai_pada);
        $mttrMenit = $selesai->isEmpty() ? null
            : (int) round($selesai->avg(fn($t) => $t->created_at->diffInMinutes($t->selesai_pada)));

        return view('livewire.tiket', [
            'daftarTiket' => $daftarTiket,
            'mttr' => $mttrMenit === null ? '-' : $this->formatDurasi($mttrMenit),
            'jumlahSelesai' => $selesai->count(),
            'peringatanTanpaTiket' => Peringatan::with('ont.titikJaringan')
                ->where('status', 'aktif')
                ->whereDoesntHave('tiket', fn($q) => $q->where('status', '!=', 'selesai'))
                ->orderByDesc('terdeteksi_pada')
                ->get(),
            'daftarTeknisi' => User::where('role', UserRole::Teknisi)->orderBy('name')->get(),
        ]);
    }

    private function pastikanAdmin(): void
    {
        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user?->isAdmin(), 403);
    }

    private function pastikanBolehUbah(TiketModel $tiket): void
    {
        /** @var User|null $user */
        $user = Auth::user();
        abort_unless($user && ($user->isAdmin() || $tiket->teknisi_id === $user->id), 403);
    }

    private function formatDurasi(int $menit): string
    {
        if ($menit < 60) {
            return $menit . ' menit';
        }
        $jam = intdiv($menit, 60);
        $sisa = $menit % 60;

        return $jam . ' jam' . ($sisa ? ' ' . $sisa . ' menit' : '');
    }
}
