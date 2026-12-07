<?php

namespace App\Features;

/**
 * Phase 1b — tagging people on events and personal calendar shares (spec
 * §7, §22): one-way Partner / Full read / Tagged only, offered and only in
 * force once accepted. Needs `calendar` too — there's nothing to share
 * without it.
 */
class Sharing extends StagedFeature
{
    public string $name = 'sharing';

    public string $description = 'Sharing: tag people on events, and share your calendar one-way (Partner / Full read / Tagged only), offered and accepted (Phase 1b).';

    public Rollout $stage = Rollout::Admins;
}
