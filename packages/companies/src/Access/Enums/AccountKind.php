<?php

declare(strict_types=1);

namespace Kern\Companies\Access\Enums;

/**
 * Who holds an API account (ADR 0033 §6). Only programs for now: a service an administrator names and gives keys
 * to — a site that shows the register, a script of the office's own. A person signing in on the public site by an
 * emailed link is a second kind, added with that site.
 */
enum AccountKind: string
{
    case Service = 'service';
}
