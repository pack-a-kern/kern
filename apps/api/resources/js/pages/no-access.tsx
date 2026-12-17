import { type JSX } from 'react';
import { NoAccess } from '../components/NoAccess';
import { Page } from '../components/panel';
import { useTranslation } from '../i18n';

/**
 * What the server answers, in place of a page, when the route's permission refuses the account
 * (`bootstrap/app.php`). Rendered by the server before the page it stands for ever loads, so every protected
 * screen refuses the same way and at once, without code of its own.
 */
export default function NoAccessPage(): JSX.Element {
    const { t } = useTranslation();

    return (
        <Page title={t((d) => d.common.noAccessTitle)}>
            <NoAccess message={t((d) => d.common.noAccessMessage)} />
        </Page>
    );
}
