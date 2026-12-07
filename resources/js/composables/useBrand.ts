import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

export type Brand = {
    logoUrl: string | null;
    supportEmail: string | null;
    poweredBy: string | null;
    loginHeading: string | null;
    loginText: string | null;
};

/** The white-label brand of the current domain; null on the platform's own. */
export function useBrand() {
    const page = usePage();
    const brand = computed(() => (page.props.brand as Brand | null | undefined) ?? null);

    return {
        brand,
        isCustom: computed(() => brand.value !== null),
        logoUrl: computed(() => brand.value?.logoUrl ?? null),
    };
}
