<?php

namespace App\Http\Controllers;

use App\Services\CampaignCreator;
use App\Services\CampaignPlannerService;
use App\Services\CampaignScheduleGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CampaignController extends Controller
{
    public function __construct(
        private readonly CampaignPlannerService $planner,
        private readonly CampaignScheduleGenerator $generator,
        private readonly CampaignCreator $creator,
    ) {}

    public function create(): View
    {
        $accounts = $this->planner->eligibleAccounts();
        $sharedGroups = $this->planner->buildSharedGroupsMatrix($accounts);
        $tz = (string) config('rajahemat.display_timezone', 'Asia/Jakarta');

        return view('campaigns.create', [
            'accounts' => $accounts,
            'sharedGroups' => $sharedGroups,
            'idempotencyKey' => (string) Str::uuid(),
            'todayWib' => CarbonImmutable::now($tz)->format('Y-m-d'),
            'staggerDefaultMinSec' => (int) config('rajahemat.stagger_default_min_sec', 20),
            'staggerDefaultMaxSec' => (int) config('rajahemat.stagger_default_max_sec', 45),
        ]);
    }

    public function matchMessages(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_ids' => ['required', 'array', 'min:1'],
            'account_ids.*' => ['required', 'uuid'],
            'reference_caption' => ['nullable', 'string', 'max:4096'],
        ]);

        $eligible = $this->planner->eligibleAccounts()->keyBy('id');
        $selected = collect($data['account_ids'])
            ->unique()
            ->map(fn ($id) => $eligible->get($id))
            ->filter()
            ->values();

        $results = $this->planner->matchMessagesForAccounts(
            $selected,
            (string) ($data['reference_caption'] ?? '')
        );

        return response()->json(['results' => $results]);
    }

    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_ids' => ['required', 'array', 'min:1'],
            'account_ids.*' => ['required', 'uuid'],
            'group_keys' => ['required', 'array', 'min:1'],
            'group_keys.*' => ['required', 'string', 'max:64'],
            'start_date_wib' => ['required', 'date_format:Y-m-d'],
            'days' => ['required', 'integer', 'min:1', 'max:7'],
            'active_start_wib' => ['required', 'string', 'max:5'],
            'active_end_wib' => ['required', 'string', 'max:5'],
            'interval_min_hours' => ['required', 'integer', 'min:1', 'max:12'],
            'interval_max_hours' => ['required', 'integer', 'min:1', 'max:12'],
            'max_groups_per_account_per_session' => ['nullable', 'integer', 'min:1', 'max:100'],
            'stagger_min_sec' => ['required', 'integer', 'min:0', 'max:300'],
            'stagger_max_sec' => ['required', 'integer', 'min:0', 'max:300'],
            'seed' => ['nullable', 'integer'],
        ]);

        $accounts = $this->planner->eligibleAccounts();
        $sharedGroups = $this->planner->buildSharedGroupsMatrix($accounts);
        $plan = $this->generator->generate($accounts, $sharedGroups, $data);

        $flatDispatches = [];
        foreach ($plan['sessions'] as $session) {
            foreach ($session['dispatches'] as $d) {
                $flatDispatches[] = $d;
            }
        }

        $safetyWarnings = $this->planner->evaluateSafetyWarnings($flatDispatches);
        $warnings = array_values(array_unique(array_merge($plan['generator_warnings'], $safetyWarnings)));

        return response()->json([
            'seed' => $plan['seed'],
            'sessions' => $plan['sessions'],
            'summary' => $plan['summary'],
            'warnings' => $warnings,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if (! $request->has('dispatches') && $request->filled('plan_json')) {
            $decoded = json_decode((string) $request->input('plan_json'), true);
            if (! is_array($decoded)) {
                throw ValidationException::withMessages([
                    'dispatches' => 'Data rencana kampanye tidak valid. Buat ulang preview terlebih dahulu.',
                ]);
            }
            $request->merge(['dispatches' => $decoded]);
        }

        $maxTotal = max(1, (int) config('rajahemat.campaign_max_dispatches', 150));

        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'dispatches' => ['required', 'array', 'min:1', "max:{$maxTotal}"],
            'dispatches.*.telegram_account_id' => ['required', 'uuid'],
            'dispatches.*.source_message_id' => ['required', 'integer'],
            'dispatches.*.source_message_date_utc' => ['nullable', 'integer'],
            'dispatches.*.source_caption' => ['nullable', 'string', 'max:4096'],
            'dispatches.*.photo_file_id' => ['nullable', 'integer'],
            'dispatches.*.targets' => ['required', 'array', 'min:1'],
            'dispatches.*.targets.*.saved_group_id' => ['required', 'integer'],
            'dispatches.*.targets.*.scheduled_for_utc' => ['required', 'integer'],
        ]);

        $dispatches = $this->creator->create($data);
        $totalTargets = $dispatches->sum(fn ($d) => $d->targets()->count());
        $accountCount = $dispatches->pluck('telegram_account_id')->unique()->count();

        return redirect()->route('schedules.index')
            ->with(
                'status',
                "Kampanye multi-akun dikonfirmasi: {$dispatches->count()} pengiriman terjadwal di {$accountCount} akun ({$totalTargets} target total) masuk antrean."
            );
    }
}
