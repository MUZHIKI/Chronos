<?php

namespace App\Planning;

final class RecommendedPlan implements PlanPolicy
{
    public function allows(array $before, array $after): bool
    {
        return $after['deficit_minutes'] <= $before['deficit_minutes'];
    }
}
