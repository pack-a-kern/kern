<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Kern\Operations\Tests\TestCase;

/*
 * Only `Integration/` boots Laravel: the proof that this package installs into an empty application with
 * nothing but the core. `Unit/` is plain PHP over the task declarations — no container, no schema.
 */
uses(TestCase::class, RefreshDatabase::class)->in('Integration');
