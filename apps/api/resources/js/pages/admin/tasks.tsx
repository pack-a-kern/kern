import type { JSX } from 'react';

import OperationTasks from '../../components/OperationTasks';
import { Page } from '../../components/panel';
import { useTranslation } from '../../i18n';

/** The application's scheduled tasks — an optional module's are on that module's own screen. */
export default function AdminTasks(): JSX.Element {
    const { t } = useTranslation();

    return (
        <Page title={t((d) => d.pages.adminOperations.title)} lede={t((d) => d.pages.adminOperations.description)}>
            <OperationTasks />
        </Page>
    );
}
