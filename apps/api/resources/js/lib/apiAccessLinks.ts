/** Where the register's API accounts and keys are kept: in the register, its own section of the menu (ADR 0034). */
export const API_ACCESS = '/companies/api-access';

/** The reference for whoever calls the register's API. */
export const API_ACCESS_REFERENCE = `${API_ACCESS}/reference`;

/** One API account's page. */
export function apiAccountHref(id: string): string {
    return `${API_ACCESS}/${encodeURIComponent(id)}`;
}
