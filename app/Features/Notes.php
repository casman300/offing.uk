<?php

namespace App\Features;

/**
 * Notes (spec §27): handwritten post-it notes for crewmates — draw or type,
 * keep or dismiss. A note is a message, never a reminder: no done state,
 * no due date (spec §1). Both sender and recipient need the flag.
 */
class Notes extends StagedFeature
{
    public string $name = 'notes';

    public string $description = 'Handwritten post-it notes for crewmates: draw or type, keep or dismiss.';

    public Rollout $stage = Rollout::Admins;
}
