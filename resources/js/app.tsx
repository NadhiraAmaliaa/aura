import "../css/app.css";
import "./bootstrap";

import { createInertiaApp } from "@inertiajs/react";
import { resolvePageComponent } from "laravel-vite-plugin/inertia-helpers";
import { createRoot } from "react-dom/client";
import { Toaster } from "@/Components/ui/sonner";

// Tab titles read "<page> - <app name>" (e.g. "Login - AURA"). VITE_APP_NAME
// follows APP_NAME in .env and is fixed at build time.
const appName = import.meta.env.VITE_APP_NAME || "AURA";

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.tsx`,
            import.meta.glob("./Pages/**/*.tsx"),
        ),
    setup({ el, App, props }) {
        createRoot(el).render(
            <>
                <App {...props} />
                <Toaster />
            </>,
        );
    },
    progress: {
        color: "#16a34a",
    },
});
