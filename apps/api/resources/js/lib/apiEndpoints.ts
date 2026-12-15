import type { KeyApiEndpoint } from '../types/companiesAccess';

/** A method's colour: a read in teal, a change in orange — always beside its name. */
export const METHOD_TONE: Record<string, string> = { GET: 'tone-teal', POST: 'tone-orange' };

/** An endpoint's own name in a list: its method and address. */
export function endpointKey(endpoint: KeyApiEndpoint): string {
    return `${endpoint.method} ${endpoint.path}`;
}
