<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Familiarisation;
use App\Models\Subfamiliarisation;
use App\Services\SubfamiliarisationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class FamiliarisationController extends Controller
{
    public function __construct(
        private readonly SubfamiliarisationService $subfamiliarisationService,
    ) {}

    public function index(): JsonResponse
    {
        try {
            $payload = Cache::remember(
                'api:familiarisations:index',
                config('moodle.familiarisations_cache_ttl', 120),
                fn () => $this->buildPayload(),
            );

            return response()->json($payload, 200);

        } catch (\Exception $e) {
            Log::error('Failed to retrieve familiarisations', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'error' => 'Failed to retrieve familiarisations',
            ], 500);
        }
    }

    private function buildPayload(): array
    {
        $familiarisations = Familiarisation::with(['user', 'sector'])
            ->get()
            ->map(fn ($fam) => [
                'vatsim_id' => $fam->user->vatsim_id,
                'sector' => $fam->sector->name,
                'fir' => $fam->sector->fir,
            ])
            ->all();

        return [
            'data' => $familiarisations,
            'subfamiliarisation_qualifications' => $this->getSubfamiliarisationQualifications(),
        ];
    }

    private function getSubfamiliarisationQualifications(): array
    {
        $qualifications = [];

        foreach (Subfamiliarisation::with(['primarySector', 'secondarySector'])->get() as $subfamiliarisation) {
            $candidates = Familiarisation::with('user')
                ->whereIn('familiarisation_sector_id', $subfamiliarisation->sectorIds())
                ->get()
                ->groupBy('user_id')
                ->filter(fn ($fams) => $fams->count() === 1);

            foreach ($candidates as $fams) {
                $user = $fams->first()->user;

                if (! $this->subfamiliarisationService->qualifiesViaSubfamiliarisation($user, $subfamiliarisation)) {
                    continue;
                }

                $grantedSector = $subfamiliarisation->primary_sector_id === $fams->first()->familiarisation_sector_id
                    ? $subfamiliarisation->secondarySector
                    : $subfamiliarisation->primarySector;

                $qualifications[] = [
                    'vatsim_id' => $user->vatsim_id,
                    'subfamiliarisation' => $subfamiliarisation->name,
                    'granted_sector' => $grantedSector->name,
                    'granted_fir' => $grantedSector->fir,
                ];
            }
        }

        return $qualifications;
    }
}
