<?php

namespace App\Planning;

final class ManualPlan implements PlanPolicy
{
    public function allows(array $before, array $after): bool
    {
        return true;
    }
}
