import { type JSX } from 'react';
import { router } from '@inertiajs/react';
import { ArrowLeft, ShieldOff } from 'lucide-react';
import { EmptyState, PanelButton } from './panel';
import { useTranslation } from '../i18n';

/**
 * What a screen shows someone it refuses: what was refused, who can give access, and a way back — the
 * app's empty state rather than a sentence of grey text, which read as a page that failed to load.
 *
 * The server answers a refused page with this before the page loads (`pages/no-access.tsx`); a screen shows
 * it itself only when its data is refused after loading — a role taken away while the page was open.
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
