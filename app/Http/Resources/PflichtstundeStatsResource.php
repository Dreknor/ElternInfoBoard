<?php

namespace App\Http\Resources;

use App\Settings\PflichtstundenSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Class PflichtstundeStatsResource
 *
 * API Resource für Pflichtstunden-Statistiken.
 *
 * @package App\Http\Resources
 */
class PflichtstundeStatsResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $settings = app(PflichtstundenSetting::class);
        $showRanking = (bool) $settings->gamification_show_ranking;
        $showComparison = (bool) $settings->gamification_show_comparison;

        return [
            'progress' => [
                'percent' => $this->resource['your_progress'],
                'total_minutes_completed' => $this->resource['total_minutes_completed'],
                'total_hours_completed' => $this->resource['total_hours_completed'],
                'required_minutes' => $this->resource['required_minutes'],
                'required_hours' => $this->resource['required_hours'],
                'open_minutes' => $this->resource['open_minutes'],
                'open_hours' => $this->resource['open_hours'],
                'opening_balance_minutes' => $this->resource['opening_balance_minutes'] ?? 0,
                'closing_balance_minutes' => $this->resource['closing_balance_minutes'] ?? 0,
                'carryover_preview_minutes' => $this->resource['carryover_preview_minutes'] ?? 0,
                'mode' => $this->resource['rule_mode'] ?? 'standard',
                'is_completed' => $this->resource['your_progress'] >= 100,
            ],
            // Platz und Vergleich mit anderen Familien nur, wenn die Schule sie freigibt (wie im Web) –
            // sonst null, damit App und MCP keine Daten über andere Familien bekommen.
            'ranking' => [
                'your_rank' => $showRanking ? $this->resource['your_rank'] : null,
                'total_families' => $showRanking ? $this->resource['total_parents'] : null,
                'avg_progress' => $showComparison ? $this->resource['avg_progress'] : null,
                'better_than_average' => $showComparison ? $this->resource['your_progress'] > $this->resource['avg_progress'] : null,
            ],
            'payment' => [
                'remaining_payment' => $this->resource['remaining_payment'],
                'currency' => '€',
            ],
            // Pflichtstunden-Einheit (Familie bzw. zusammengefasste Familien, §6.2)
            'unit' => isset($this->resource['unit']) ? [
                'label' => $this->resource['unit']['label'],
                'members' => $this->resource['unit']['members'],
                'required_minutes' => $this->resource['unit']['required_minutes'],
                'children_counted' => $this->resource['unit']['children_counted'],
                'basis' => app(\App\Services\Pflichtstunden\PflichtstundenService::class)->basis(),
                'shared_mode' => app(\App\Services\Pflichtstunden\PflichtstundenService::class)->mode(),
                'basis_description' => app(\App\Services\Pflichtstunden\PflichtstundenService::class)->basisDescription(),
            ] : null,
        ];
    }
}
