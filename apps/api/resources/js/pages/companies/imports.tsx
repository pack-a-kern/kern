import type { JSX } from 'react';

import OperationTasks from '../../components/OperationTasks';
import { Page } from '../../components/panel';
import { useTranslation } from '../../i18n';

/**
 * The companies imports: the same tasks console as the application's, showing the register's tasks alone —
 * when each runs, how the last run went, and a button to run one now. The reference data comes first; every
 * other import refuses until it has loaded once.
 */
export default function CompaniesImports(): JSX.Element {
    const { t } = useTranslation();

    return (
        <Page title={t((d) => d.pages.companiesImports.title)} lede={t((d) => d.pages.companiesImports.description)}>
            <OperationTasks module="companies" />
        </Page>
    );
}
