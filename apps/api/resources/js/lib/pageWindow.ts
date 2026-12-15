/**
 * The page numbers to draw, with `null` standing for a gap.
 *
 * Seven slots, always, once there is anything to collapse: first and last are always reachable in
 * one click, and the rest is a run around where you are. A window of the current page ± 1 was
 * narrower near the ends — page 2 of 100 drew four slots and page 50 drew seven — so the control
 * changed width as you paged through it and the numbers moved under the cursor. At the ends the run
 * is spent on the five pages you can actually reach from there instead.
 */
export function pageWindow(current: number, total: number): (number | null)[] {
    if (total <= 7) {
        return Array.from({ length: total }, (_, index) => index + 1);
    }

    if (current <= 4) {
        return [1, 2, 3, 4, 5, null, total];
    }

    if (current >= total - 3) {
        return [1, null, total - 4, total - 3, total - 2, total - 1, total];
    }

    return [1, null, current - 1, current, current + 1, null, total];
}
