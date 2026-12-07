<?php

namespace App\Services\Campaigns;

/** Selection capacity only; never changes the dispatcher, SMTP quotas or authorization. */
final class CampaignRecipientCapacityV3040
{
    public static function limit(): int
    {
        $effective = app(CampaignSendPolicy::class)->effective();
        $day = max(1, $effective['day']);

        // The explicitly activated Prospector policy replaces the old fixed 1,000 ceiling.
        // Without it, preserve the environment's explicit recipient cap and daily capacity.
        return $effective['source'] === 'prospector'
            ? $day
            : min($day, max(1, (int) config('campaign_mail.max_recipients', 100)));
    }

    /**
     * Keep the original eligible file order. No address is added, deleted or authorized here.
     *
     * @param  array<int, true>  $eligible
     * @param  array<int, true>  $requested
     * @return array<int, true>
     */
    public static function fit(array $eligible, array $requested, int $capacity): array
    {
        return array_slice(array_intersect_key($eligible, $requested), 0, max(0, $capacity), true);
    }
}
