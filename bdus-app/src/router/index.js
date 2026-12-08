import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { syncDarkModeWithApp } from '@/composables/useDarkMode'
import { buildNavGroups } from '@/commands/navItems'
import { navAllowed } from '@/commands/privilege'
import { useTables } from '@/composables/useTables'

const routes = [
  // ── Root redirect ──────────────────────────────────────────────────────────
  {
    path: '/',
    redirect: '/login'
  },

  // ── Public routes — no auth required ─────────────────────────────────────
  {
    path: '/login',
    component: () => import('@/views/LoginView.vue')
  },
  {
    // Same login screen, but app-scoped: the application is pre-selected in the
    // dropdown. An unauthenticated hit on /:app (or any deep link under it) is
    // bounced here so the visitor lands on the login for the app they wanted.
    // Bare /login stays the "pick an application" entry point.
    path: '/:app/login',
    component: () => import('@/views/LoginView.vue')
  },
  {
    path: '/oauth-callback',
    component: () => import('@/views/OAuthCallbackView.vue')
  },
  {
    path: '/new-app',
    component: () => import('@/views/NewAppView.vue')
  },
  {
    path: '/:app/reset-password',
    component: () => import('@/views/ResetPasswordView.vue')
  },

  // ── App routes — all under /:app ───────────────────────────────────────────
  {
    path: '/:app',
    component: () => import('@/views/HomeView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/not-authorized',
    component: () => import('@/views/NotAuthorizedView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/users',
    component: () => import('@/views/UsersView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/vocabularies',
    component: () => import('@/views/VocabulariesView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/data',
    component: () => import('@/views/DataView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/log',
    component: () => import('@/views/LogView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/backups',
    component: () => import('@/views/BackupView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/info',
    component: () => import('@/views/InfoView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/config/:panel?/:tb?',
    component: () => import('@/views/ConfigView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/lap-style/:tb',
    component: () => import('@/views/LapStyleView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/templates',
    component: () => import('@/views/TemplatesView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/history',
    component: () => import('@/views/HistoryView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/deleted-records',
    component: () => import('@/views/DeletedRecordsView.vue'),
    meta: { requiresAuth: true }
  },
  {
    // The files page is the files table of the data view (#91); the old address still works
    path: '/:app/files',
    redirect: to => ({ path: `/${to.params.app}/data`, query: { tb: 'bdus_files' } }),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/find-replace',
    component: () => import('@/views/SearchReplaceView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/matrix/:tb',
    component: () => import('@/views/MatrixView.vue'),
    meta: { requiresAuth: true }
  },
  {
    // :id is either a numeric record id or the literal string 'new'
    path: '/:app/record/:tb/:id',
    component: () => import('@/views/RecordView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/record/:tb',
    redirect: to => ({ path: `/${to.params.app}/record/${to.params.tb}/new` })
  },
  {
    path: '/:app/geoface/:tb',
    component: () => import('@/views/GeofaceView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/import',
    component: () => import('@/views/ImportView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/free-sql',
    component: () => import('@/views/FreeSqlView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/assemblages',
    component: () => import('@/views/AssemblagesView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/charts',
    component: () => import('@/views/ChartsView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/charts/new',
    component: () => import('@/views/ChartsView.vue'),
    meta: { requiresAuth: true }
  },
  {
    // Dedicated read (view/run) and edit URLs so a saved chart is
    // bookmarkable/shareable and the browser back/forward history works,
    // instead of both living behind the same /charts URL as component state.
    path: '/:app/charts/:id(\\d+)/edit',
    component: () => import('@/views/ChartsView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/charts/:id(\\d+)',
    component: () => import('@/views/ChartsView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/chrono/:tb',
    component: () => import('@/views/ChronoTimelineView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/migrations',
    component: () => import('@/views/MigrationsView.vue'),
    meta: { requiresAuth: true }
  },
  {
    path: '/:app/upgrade',
    component: () => import('@/views/MinorUpgradeView.vue'),
    meta: { requiresAuth: true }
  },

  // ── Catch-all — no route matched ──────────────────────────────────────────
  {
    path: '/:pathMatch(.*)*',
    redirect: to => {
      console.warn('[router] No route matched:', to.fullPath, '— redirecting to /login')
      return '/login'
    }
  }
]

// Migrate links from the pre-history-mode (hash) era: an old URL such as
//   https://host/#/cuka/data   is rewritten in place to   https://host/cuka/data
// before the router initialises, so existing bookmarks and published citations
// keep resolving.
if (typeof window !== 'undefined' && window.location.hash.startsWith('#/')) {
  window.history.replaceState(null, '', window.location.hash.slice(1))
}

const router = createRouter({
  // Clean-path (history) routing. The SPA owns the origin root; nginx and the
  // Vite dev server both fall back to index.html for unknown paths. The backend
  // is reached via /index.php, /projects, /cache, the app-independent /api/…
  // surface, and the app-scoped /{app}/api/… surface (v5.9.0) — all proxied,
  // so `api`, `index.php`, `projects`, `cache` are reserved and rejected as
  // application names (see CreateApp::RESERVED_NAMES on the backend).
  history: createWebHistory(import.meta.env.BASE_URL),
  routes,
  scrollBehavior(to, from, savedPosition) {
    return savedPosition || { top: 0 }
  }
})

router.beforeEach(async (to) => {
  if (!to.meta.requiresAuth) return true

  // Token is validated client-side (expiry check). Signature verification
  // happens server-side on every API call; a tampered token gets a 401.
  const auth = useAuthStore()
  if (!auth.isAuthenticated()) {
    // Carry the app the visitor was heading for, so the login screen can
    // pre-select it in the dropdown.
    return { path: to.params.app ? `/${to.params.app}/login` : '/login' }
  }

  // Silently correct a stale or mistyped app name in the URL so the JWT
  // is always the source of truth for which app is active.
  if (to.params.app && to.params.app !== auth.user?.app) {
    const rest = to.path.slice(to.params.app.length + 1)
    return { path: `/${auth.user.app}${rest}`, query: to.query }
  }

  // Screens listed in the navigation menu need the same privilege as their menu
  // entry (commands/navItems.js is the single source). UX only: the API refuses
  // the calls anyway, this just avoids showing a screen that cannot work.
  const app = to.params.app
  if (app && to.path !== `/${app}/not-authorized`) {
    const item = navItemFor(app, to.path)
    if (item) {
      const level = auth.user?.privilege_value
      let ok = navAllowed(item, level)
      if (!ok && item.groupAction) {
        // Level Enter: the group rules decide, and they are known once the table list is loaded.
        const { tables, loadTables } = useTables()
        try { await loadTables() } catch { /* denied below */ }
        ok = navAllowed(item, level, tables.value)
      }
      if (!ok) return { path: `/${app}/not-authorized` }
    }
  }

  return true
})

/** Navigation item a path belongs to; null when none listed. */
function navItemFor(app, path) {
  for (const group of buildNavGroups(app)) {
    for (const item of group.items) {
      if (item.to === `/${app}`) continue // dashboard: any logged-in user
      if (path === item.to || path.startsWith(item.to + '/')) return item
    }
  }
  return null
}

router.afterEach(syncDarkModeWithApp)

export default router
