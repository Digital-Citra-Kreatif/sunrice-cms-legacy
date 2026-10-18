import { usePage } from '@inertiajs/react';
import { adminUrl } from '@/lib/route';
import type { NavGroup, NavItem, SharedProps } from '@/types';

export interface NavMatch {
    group: NavGroup;
    /** The sidebar item: the link itself, or the parent of the matched submenu link. */
    item: NavItem;
    /** The matched link: `item` itself, or one of its submenu's links. */
    link: NavItem;
}

/**
 * The navigation link whose URL is the longest prefix of the current page
 * (submenu links included), used for the active sidebar state,
 * breadcrumbs and the document title.
 */
export function useNavMatch(): NavMatch | null {
    const { navigation, adminPath } = usePage<SharedProps>().props;
    const path = usePage().url.split('?')[0];

    let best: NavMatch | null = null;
    let bestLength = 0;
    const consider = (group: NavGroup, item: NavItem, link: NavItem) => {
        if (link.external) return;
        const href = adminUrl(link.href, adminPath);
        if ((path === href || path.startsWith(`${href}/`)) && href.length > bestLength) {
            best = { group, item, link };
            bestLength = href.length;
        }
    };
    for (const group of navigation ?? []) {
        for (const item of group.items) {
            if (item.items?.length) {
                item.items.forEach((child) => consider(group, item, child));
            } else {
                consider(group, item, item);
            }
        }
    }

    return best;
}
