<?php

namespace App\Services\Proposals;

use App\Models\EcProposal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class ProposalRevisionListV304
{
    /**
     * Only explicit parent relationships are grouped. A published version wins over
     * a pending revision; among equivalent versions use revision and id descending.
     *
     * @return literal-string
     */
    public static function currentSql(): string
    {
        return <<<'SQL'
            NOT EXISTS (
                SELECT 1 FROM ec_proposals AS sibling
                WHERE (sibling.id = COALESCE(ec_proposals.parent_id, ec_proposals.id)
                    OR sibling.parent_id = COALESCE(ec_proposals.parent_id, ec_proposals.id))
                AND (
                    (CASE WHEN sibling.status IN ('draft','generating','generation_failed') THEN 0 ELSE 1 END)
                        > (CASE WHEN ec_proposals.status IN ('draft','generating','generation_failed') THEN 0 ELSE 1 END)
                    OR (
                        (CASE WHEN sibling.status IN ('draft','generating','generation_failed') THEN 0 ELSE 1 END)
                            = (CASE WHEN ec_proposals.status IN ('draft','generating','generation_failed') THEN 0 ELSE 1 END)
                        AND (sibling.revision > ec_proposals.revision
                            OR (sibling.revision = ec_proposals.revision AND sibling.id > ec_proposals.id))
                    )
                )
            )
            SQL;
    }

    /** @return literal-string */
    public static function pendingSql(): string
    {
        return <<<'SQL'
            (SELECT COUNT(*) FROM ec_proposals AS pending_revision
             WHERE pending_revision.parent_id = COALESCE(ec_proposals.parent_id, ec_proposals.id)
               AND pending_revision.revision > ec_proposals.revision
               AND pending_revision.status IN ('draft','generating','generation_failed')) AS pending_revisions_v304
            SQL;
    }

    /** @return Builder<EcProposal> */
    private static function family(EcProposal $proposal): Builder
    {
        $root = (int) ($proposal->parent_id ?: $proposal->id);

        return EcProposal::query()->where(static function ($query) use ($root): void {
            $query->where('ec_proposals.id', $root)->orWhere('ec_proposals.parent_id', $root);
        });
    }

    /** @return Collection<int, EcProposal> */
    public static function versions(EcProposal $proposal): Collection
    {
        return self::family($proposal)->orderByDesc('revision')->orderByDesc('id')->get();
    }

    public static function current(EcProposal $proposal): EcProposal
    {
        return self::family($proposal)->whereRaw(self::currentSql())->firstOrFail();
    }
}
