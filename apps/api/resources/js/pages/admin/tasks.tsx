import type { JSX } from 'react';
import OperationTasks from '../../components/OperationTasks';
import { Page } from '../../components/panel';
import { useTranslation } from '../../i18n';
import { useWorkspaces } from '../../lib/sharedProps';

/**
 * The scheduled tasks of the workspace a person is in (ADR 0034): TaxOS's, or the register's imports — the same
 * console either way, never both lists at once.
 */
export default function AdminTasks(): JSX.Element {
    const { t } = useTranslation();
    const inRegister = useWorkspaces().active === 'companies';

    return (
        <Page
            title={t((d) => d.pages.adminOperations.title)}
            lede={t((d) =>
                inRegister ? d.pages.adminOperations.companiesDescription : d.pages.adminOperations.description,
            )}
        >
            {inRegister ? <OperationTasks module="companies" /> : <OperationTasks />}
        </Page>
    );
}
