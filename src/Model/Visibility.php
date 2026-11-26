<?php

declare(strict_types=1);

namespace Filevora\Model;

/** Stored as the string value. Use tryFrom() when reading rows. */
enum Visibility: string
{
    case Private = 'private';
    case Public = 'public';
}
