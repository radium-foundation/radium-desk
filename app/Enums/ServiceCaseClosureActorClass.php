<?php

namespace App\Enums;

enum ServiceCaseClosureActorClass: string
{
    case Agent = 'agent';
    case Admin = 'admin';
    case System = 'system';
}
