import { type JSX, type ReactNode } from 'react';
import { router } from '@inertiajs/react';
import { ArrowLeft, ShieldOff } from 'lucide-react';
import { EmptyState, PanelButton } from './panel';
import { useTranslation } from '../i18n';
import { useHasPermission } from '../lib/sharedProps';

/**
 * What a screen shows someone it refuses: what was refused, who can give access, and a way back — the
 * app's empty state rather than a sentence of grey text, which read as a page that failed to load.
 *
 * The menu hides what an account may not open, so this is reached by an address typed or kept from
 * before a role changed. The server refuses the data either way; this only says so properly.
 */
export function NoAccess({ message }: { message: string }): JSX.Element {
    const { t } = useTranslation();

    return (
        <div className="mx-auto w-full max-w-lg pt-10">
            <EmptyState
                icon={<ShieldOff className="size-5" />}
                title={message}
                description={t((d) => d.common.noAccessHint)}
                action={
                    <PanelButton
                        primary
                        onClick={() => {
                            router.visit('/');
                        }}
                    >
                        <ArrowLeft className="size-3.5" aria-hidden="true" />
                        {t((d) => d.common.backHome)}
                    </PanelButton>
                }
            />
        </div>
    );
}

/**
 * A screen's body, or its refusal, decided before the body mounts — from the permissions the page arrived
 * with. The body would otherwise draw itself and ask the server first, and the refusal replace it a moment
 * later. The body keeps its own 403 handling for a role taken away since the page was loaded.
 */
export function RequirePermission({
    permission,
    message,
    children,
}: {
    permission: string;
    message: string;
    children: ReactNode;
}): JSX.Element {
    return useHasPermission(permission) ? <>{children}</> : <NoAccess message={message} />;
}
