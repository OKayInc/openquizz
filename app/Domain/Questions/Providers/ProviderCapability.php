<?php

namespace App\Domain\Questions\Providers;

enum ProviderCapability: string
{
    case Import = 'import';
    case Generation = 'generation';
    case Review = 'review';
    case FactCheck = 'fact_check';
    case Graphics = 'graphics';
    case Performance = 'performance';
}
