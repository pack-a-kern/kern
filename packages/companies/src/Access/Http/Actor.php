<?php

declare(strict_types=1);

namespace Kern\Companies\Access\Http;

use Illuminate\Http\Request;
use LogicException;

/** The signed-in person an admin change is recorded against. The routes require one; none is a mounting error. */
final class Actor
{
    public static function id(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();

        if (! is_string($id) || $id === '') {
            throw new LogicException('API access is managed only behind a sign-in.');
        }

        return $id;
    }
}
