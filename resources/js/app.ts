import { createInertiaApp } from '@inertiajs/vue3';
import { ModalRoot, putConfig } from '@inertiaui/modal-vue';
import { createApp, defineComponent, h } from 'vue';
import type { DefineComponent } from 'vue';
import '../css/app.css';
import {
    Toaster as NotificationsToaster,
    initNotifications,
    toast,
} from '@inertiaui/notifications-vue';
import {
    applyFormDefaults,
    bridgeInertiaUIToasts,
    initializeTheme,
    syncTimezoneCookie,
} from '@kit/ui';
import { honourReducedMotion } from '@/lib/reduced-motion';
import ShellLayout from '@/layouts/ShellLayout.vue';
import PublicShell from '@/pages/Workspace/Partials/PublicShell.vue';

// The kit's public pages (Public/*, a legal or help document) sit in its PublicShell, given its CTA's URLs once (docs/public-shell.md). A guest's error page keeps
// the GuestShell: ShellLayout gives it the error's title as its h1, which PublicShell does not draw.
const PublicLayout = defineComponent(
    (_, { slots }) =>
        () =>
            h(
                PublicShell,
                { signInUrl: '/login', workspaceUrl: '/me/workspaces' },
                slots,
            ),
);

// Pages live at ./pages/<Resource>/<Section>/Page.vue and declare no layout: the shell is the server's pick (`shell.kind`: guest, focus or app, fed by the
// backend's shared `shell`), and a page inside a folder that has a Layout.vue (pages/Workspace/Settings, pages/Workspace/Account) is wrapped in that one too,
// the nearest one up its own resource folder. Those sublayouts are imported eagerly so moving between siblings keeps the same instance mounted. A Layout.vue at
// the pages root or directly in `Workspace` (the kit's own shell component, not a layout to use) is never picked.
const pages = import.meta.glob<DefineComponent>('./pages/**/Page.vue');
const sublayouts = import.meta.glob<DefineComponent>(
    './pages/*/*/**/Layout.vue',
    { eager: true, import: 'default' },
);

function nearestPageLayout(name: string): DefineComponent | null {
    const folders = name.split('/').slice(0, -1);

    for (let depth = folders.length; depth >= 2; depth--) {
        const layout =
            sublayouts[
                `./pages/${folders.slice(0, depth).join('/')}/Layout.vue`
            ];

        if (layout) {
            return layout;
        }
    }

    return null;
}

// A saved Inertia <Form> takes what it saved as its defaults, so it is no longer unsaved and the leave prompt stops (tey/kit docs/submit-form.md).
applyFormDefaults();

// Toasts render through Inertia Notifications, as AB's do; the shell's one <Toaster> stays the only one mounted (tey/kit docs/toasts.md).
initNotifications();
bridgeInertiaUIToasts({ Toaster: NotificationsToaster, toast });

createInertiaApp({
    resolve: async (name) => {
        const page = pages[`./pages/${name}.vue`];

        if (!page) {
            throw new Error(`Unknown page: ${name}`);
        }

        return page();
    },
    layout: (name) => {
        if (name.startsWith('Public/')) {
            return PublicLayout;
        }

        const sublayout = nearestPageLayout(name);

        // The server names the shell per request (`shell.kind`): app, guest or focus.
        return sublayout ? [ShellLayout, sublayout] : ShellLayout;
    },
    setup({ el, App, props, plugin }) {
        // Server-driven modals (inertiaui/modal v4): ModalRoot wraps the App, so no slot is needed in a layout.
        const app = createApp({
            render: () => h(ModalRoot, null, { default: () => h(App, props) }),
        });
        app.use(plugin)
            .directive('focus', {
                mounted: (element: HTMLElement, binding) => {
                    if (binding.value !== false) {
                        element.focus();
                    }
                },
            })
            .mount(el);
    },
});

initializeTheme();
// The browser's zone goes to the server in the `tz` cookie, set once and rewritten only when it changes.
syncTimezoneCookie();
// Not the browser's native <dialog>: it sits in the top layer, above every <Dialog> that a modal opens over itself.
putConfig({ useNativeDialog: false });
honourReducedMotion();
