<?php

namespace App\Planning;

interface PlanPolicy
{
    public function allows(array $before, array $after): bool;
}
