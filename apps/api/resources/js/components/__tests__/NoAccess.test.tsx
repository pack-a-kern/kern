import type { JSX } from 'react';
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { RequirePermission } from '../NoAccess';

const page = vi.hoisted(() => ({ permissions: [] as string[] }));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { auth: { user: { id: 'u-1', permissions: page.permissions } } } }),
    router: { visit: vi.fn() },
}));

/** Stands in for a screen's body: rendering it would be the request the refusal must not wait for. */
const body = vi.fn(() => <p>the audit trail</p>);

function Body(): JSX.Element {
    return body();
}

describe('RequirePermission', () => {
    afterEach(() => {
        cleanup();
        body.mockClear();
        page.permissions = [];
    });

    it('refuses at once, without mounting the screen, when the account lacks the permission', () => {
        render(
            <RequirePermission permission="audit.view" message="No access to the audit log.">
                <Body />
            </RequirePermission>,
        );

        expect(screen.getByText('No access to the audit log.')).toBeTruthy();
        expect(screen.getByRole('button')).toBeTruthy();
        expect(body).not.toHaveBeenCalled();
    });

    it('shows the screen to an account that holds it', () => {
        page.permissions = ['audit.view'];

        render(
            <RequirePermission permission="audit.view" message="No access to the audit log.">
                <Body />
            </RequirePermission>,
        );

        expect(screen.getByText('the audit trail')).toBeTruthy();
        expect(screen.queryByText('No access to the audit log.')).toBeNull();
    });
});
