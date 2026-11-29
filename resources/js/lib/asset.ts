import { PageProps } from "@/types";
import { usePage } from "@inertiajs/react";

/**
 * Build URLs for files in Laravel's public/ directory.
 *
 * Uses the app base URL that Laravel sends with every page (Ziggy), so the
 * same code works at a domain root (Herd) and in a sub-directory such as
 * /aura/public/. A root-relative "/images/..." path would skip the sub-directory.
 */
export function useAssetUrl(): (path: string) => string {
    const baseUrl = usePage<PageProps>().props.ziggy.url.replace(/\/+$/, "");

    return (path) => `${baseUrl}/${path.replace(/^\/+/, "")}`;
}
