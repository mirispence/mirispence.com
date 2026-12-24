<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

withDefaults(
    defineProps<{
        links: Array<{
            url: string | null;
            label: string;
            active: boolean;
        }>;
        /** Names the nav landmark; give each one a distinct name when a page has two. */
        label?: string;
    }>(),
    { label: 'Pagination' },
);
</script>

<template>
    <div v-if="links.length > 3" class="mt-20 flex items-center justify-center">
        <nav class="flex items-center gap-2" :aria-label="label">
            <template v-for="link in links" :key="link.label">
                <Link
                    v-if="link.url"
                    :href="link.url"
                    class="flex h-10 min-w-[2.5rem] items-center justify-center rounded-lg px-3 text-sm font-semibold transition-all"
                    :class="
                        link.active
                            ? 'bg-primary text-primary-foreground'
                            : 'border border-border bg-card text-muted-foreground hover:bg-muted hover:text-primary'
                    "
                >
                    <span v-html="link.label"></span>
                </Link>
                <span
                    v-else
                    class="flex h-10 min-w-[2.5rem] items-center justify-center rounded-lg px-3 text-sm font-medium text-placeholder"
                    v-html="link.label"
                ></span>
            </template>
        </nav>
    </div>
</template>
