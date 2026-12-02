<?php

namespace App\Http\Controllers;

use App\Exceptions\TdlibServiceException;
use App\Models\TelegramAccount;
use App\Services\AccountService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AccountController extends Controller
{
    public function __construct(private readonly AccountService $accounts) {}

    public function index(): View
    {
        $activeAccounts = TelegramAccount::active()
            ->withCount([
                'savedGroups as active_groups_count' => fn ($q) => $q->where('is_active', true),
                'dispatchTargets as pending_targets_count' => fn ($q) => $q->where('dispatch_targets.status', 'pending'),
                'dispatchTargets as scheduled_targets_count' => fn ($q) => $q->where('dispatch_targets.status', 'scheduled'),
                'groupJoinItems as pending_joins_count' => fn ($q) => $q->where('status', 'pending'),
            ])
            ->orderBy('created_at')
            ->get();

        return view('accounts.index', [
            'accounts' => $activeAccounts,
            'defaultStoreBot' => (string) config('rajahemat.store_bot_username', '@rajahemat_bot'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'store_bot_username' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $account = $this->accounts->createAccount($data['label'], $data['store_bot_username'] ?? null);

            if ($account->auth_status === 'ready') {
                return redirect()->route('accounts.index')->with('status', "Akun {$account->label} siap digunakan.");
            }

            return redirect()->route('accounts.wizard', $account);
        } catch (TdlibServiceException $e) {
            return back()->withInput()->withErrors(['label' => $e->getMessage()]);
        }
    }

    public function wizard(TelegramAccount $account): View|RedirectResponse
    {
        if ($account->auth_status === 'ready') {
            return redirect()->route('accounts.index')->with('status', "Akun {$account->label} sudah terhubung.");
        }

        return view('accounts.wizard', ['account' => $account]);
    }

    public function submitPhone(Request $request, TelegramAccount $account): RedirectResponse
    {
        $data = $request->validate([
            'phone_number' => ['required', 'string', 'min:6', 'max:32'],
        ]);

        try {
            $updated = $this->accounts->submitPhone($account, $data['phone_number']);

            return $updated->auth_status === 'ready'
                ? redirect()->route('accounts.index')->with('status', "Akun {$updated->label} berhasil terhubung.")
                : redirect()->route('accounts.wizard', $updated);
        } catch (TdlibServiceException $e) {
            return back()->withErrors(['phone_number' => $e->getMessage()]);
        }
    }

    public function submitCode(Request $request, TelegramAccount $account): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'min:2', 'max:16'],
        ]);

        try {
            $updated = $this->accounts->submitCode($account, $data['code']);

            return $updated->auth_status === 'ready'
                ? redirect()->route('accounts.index')->with('status', "Akun {$updated->label} berhasil terhubung.")
                : redirect()->route('accounts.wizard', $updated);
        } catch (TdlibServiceException $e) {
            return back()->withErrors(['code' => $e->getMessage()]);
        }
    }

    public function submitPassword(Request $request, TelegramAccount $account): RedirectResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', 'min:1'],
        ]);

        try {
            $updated = $this->accounts->submitPassword($account, $data['password']);

            return $updated->auth_status === 'ready'
                ? redirect()->route('accounts.index')->with('status', "Akun {$updated->label} berhasil terhubung.")
                : redirect()->route('accounts.wizard', $updated);
        } catch (TdlibServiceException $e) {
            return back()->withErrors(['password' => $e->getMessage()]);
        }
    }

    public function reconnect(TelegramAccount $account): RedirectResponse
    {
        try {
            $updated = $this->accounts->reconnect($account);

            if ($updated->auth_status === 'ready') {
                return redirect()->route('accounts.index')->with('status', "Akun {$updated->label} tersambung kembali.");
            }

            return redirect()->route('accounts.wizard', $updated);
        } catch (TdlibServiceException $e) {
            return back()->withErrors(['account' => $e->getMessage()]);
        }
    }

    public function disconnect(TelegramAccount $account): RedirectResponse
    {
        try {
            $this->accounts->disconnect($account);

            return redirect()->route('accounts.index')->with('status', "Koneksi sementara akun {$account->label} diputus (berkas sesi tetap disimpan).");
        } catch (TdlibServiceException $e) {
            return back()->withErrors(['account' => $e->getMessage()]);
        }
    }

    public function logout(TelegramAccount $account): RedirectResponse
    {
        try {
            $this->accounts->logout($account);

            return redirect()->route('accounts.index')->with('status', "Akun {$account->label} berhasil logout dan sesi dihapus.");
        } catch (TdlibServiceException $e) {
            return back()->withErrors(['account' => $e->getMessage()]);
        }
    }

    public function archive(TelegramAccount $account): RedirectResponse
    {
        $this->accounts->archive($account);

        return redirect()->route('accounts.index')->with('status', "Akun {$account->label} diarsipkan. Riwayat pengiriman tetap aman.");
    }

    public function resolveStoreBot(Request $request, TelegramAccount $account): RedirectResponse
    {
        $data = $request->validate([
            'store_bot_username' => ['required', 'string', 'min:2', 'max:120'],
        ]);

        try {
            $updated = $this->accounts->resolveStoreBot($account, $data['store_bot_username']);

            return redirect()->route('accounts.index')->with(
                'status',
                "Bot toko {$updated->store_bot_username} terhubung ke akun {$updated->label}."
            );
        } catch (TdlibServiceException $e) {
            return back()->withErrors(['store_bot_username' => $e->getMessage()]);
        }
    }

    public function resumeQueue(TelegramAccount $account): RedirectResponse
    {
        try {
            $this->accounts->resumePausedQueue($account);

            return redirect()->route('accounts.index')->with('status', "Antrean tertunda akun {$account->label} dilanjutkan.");
        } catch (TdlibServiceException $e) {
            return back()->withErrors(['account' => $e->getMessage()]);
        }
    }

    public function cancelQueue(TelegramAccount $account): RedirectResponse
    {
        $count = $this->accounts->cancelPausedQueue($account);

        return redirect()->route('accounts.index')->with('status', "{$count} target tertunda pada akun {$account->label} dibatalkan.");
    }
}
