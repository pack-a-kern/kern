<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Kern\Companies\Tests\TestCase;

/*
 * `Feature/` boots Laravel over the package's migrations; `Unit/` is plain PHP over plain classes.
 */
uses(TestCase::class, RefreshDatabase::class)->in('Feature');
