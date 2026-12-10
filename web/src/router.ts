import { createRouter, createWebHistory } from 'vue-router'
import { auth } from './api'
import { session, loadMe, isSuper, isManager, hasGarage, can } from './session'
import type { Perm } from './types'

declare module 'vue-router' {
  interface RouteMeta {
    /** garage : barre latérale garage ; mending : espace interne ; bare : sans barre ; public : sans connexion */
    layout?: 'garage' | 'mending' | 'bare' | 'public'
    /** Rôle minimum : manager (gérant ou super-admin) ou super */
    role?: 'manager' | 'super'
    /** Droits : l'un d'eux suffit (dans le garage courant). */
    perm?: Perm[]
    /** Liste des voitures : sale (Vente, annonces au showroom) ou stock (Gestion de parc, tout le stock). */
    mode?: 'sale' | 'stock'
    title?: string
  }
}

const router = createRouter({
  history: createWebHistory('/app/'),
  scrollBehavior: () => ({ top: 0 }),
  routes: [
    { path: '/login', component: () => import('./views/LoginView.vue'), meta: { layout: 'public', title: 'Connexion' } },
    { path: '/invitation/:token', component: () => import('./views/InvitationView.vue'), meta: { layout: 'public', title: 'Invitation' } },
    { path: '/', component: () => import('./views/HomeView.vue'), meta: { layout: 'garage', title: 'Accueil' } },
    // Vente : les voitures au showroom, par étape de mise en vente.
    { path: '/vehicles', component: () => import('./views/StockView.vue'), meta: { layout: 'garage', mode: 'sale', title: 'Annonces' } },
    // Gestion de parc : tout le stock, les inventaires, les lieux.
    { path: '/parc', component: () => import('./views/StockView.vue'), meta: { layout: 'garage', mode: 'stock', title: 'Stock' } },
    { path: '/parc/inventaires', component: () => import('./views/InventoriesView.vue'), meta: { layout: 'garage', title: 'Inventaires simples' } },
    { path: '/parc/inventaires/:id(\\d+)', component: () => import('./views/InventoryView.vue'), meta: { layout: 'garage', title: 'Inventaire simple' } },
    { path: '/parc/lieux', component: () => import('./views/LocationsView.vue'), meta: { layout: 'garage', perm: ['settings.locations', 'settings.group'], title: 'Lieux et zones' } },
    // Ancien lien : l'ajout se fait désormais dans une modale, ouverte par-dessus Mon parc.
    { path: '/vehicles/new', redirect: { path: '/vehicles', query: { ajouter: '1' } } },
    { path: '/vehicles/inventaires', redirect: '/parc/inventaires' },
    { path: '/vehicles/inventaires/:id(\\d+)', redirect: (to) => `/parc/inventaires/${to.params.id}` },
    { path: '/vehicles/:id(\\d+)', component: () => import('./views/VehicleView.vue'), meta: { layout: 'garage', title: 'Fiche voiture' } },
    { path: '/leads', component: () => import('./views/LeadsView.vue'), meta: { layout: 'garage', role: 'manager', title: 'Demandes reçues' } },
    { path: '/leads/:id(\\d+)', component: () => import('./views/LeadView.vue'), meta: { layout: 'garage', role: 'manager', title: 'Demande' } },
    { path: '/showroom', component: () => import('./views/ShowroomView.vue'), meta: { layout: 'garage', role: 'manager', title: 'Décor photo' } },
    { path: '/site', component: () => import('./views/SiteView.vue'), meta: { layout: 'garage', role: 'manager', title: 'Mon site' } },
    { path: '/settings', component: () => import('./views/SettingsView.vue'), meta: { layout: 'garage', perm: ['settings.users'], title: 'Réglages' }, beforeEnter: (to) => (to.query.onglet === 'lieux' ? '/parc/lieux' : true) },
    { path: '/groupe', component: () => import('./views/GroupView.vue'), meta: { layout: 'garage', perm: ['settings.group'], title: 'Groupe' } },
    { path: '/inventaires', component: () => import('./views/CampaignsView.vue'), meta: { layout: 'garage', perm: ['inventory.full.manage', 'inventory.full.declare'], title: 'Inventaires complets' } },
    { path: '/inventaires/:id(\\d+)', component: () => import('./views/CampaignView.vue'), meta: { layout: 'garage', perm: ['inventory.full.manage', 'inventory.full.declare'], title: 'Inventaire complet' } },
    { path: '/mending/groups', component: () => import('./views/mending/GroupsView.vue'), meta: { layout: 'mending', role: 'super', title: 'Groupes' } },
    { path: '/mending', component: () => import('./views/mending/OverviewView.vue'), meta: { layout: 'mending', role: 'super', title: 'Espace Mending' } },
    { path: '/mending/models', component: () => import('./views/mending/ModelsView.vue'), meta: { layout: 'mending', role: 'super', title: 'Réglages photo IA' } },
    { path: '/mending/users', component: () => import('./views/mending/UsersView.vue'), meta: { layout: 'mending', role: 'super', title: 'Utilisateurs' } },
    { path: '/mending/backdrops', component: () => import('./views/mending/BackdropsView.vue'), meta: { layout: 'mending', role: 'super', title: 'Décors' } },
    { path: '/mending/comparisons', component: () => import('./views/mending/ComparisonsView.vue'), meta: { layout: 'mending', role: 'super', title: 'Comparer les modèles IA' } },
    { path: '/mending/comparisons/:id(\\d+)', component: () => import('./views/mending/ComparisonView.vue'), meta: { layout: 'mending', role: 'super', title: 'Comparatif' } },
    { path: '/:pathMatch(.*)*', component: () => import('./views/NotFoundView.vue'), meta: { layout: 'bare', title: 'Page introuvable' } },
  ],
})

router.beforeEach(async (to) => {
  if (to.meta.layout === 'public') {
    if (auth.token && to.path === '/login') {
      try {
        if (!session.loaded) await loadMe()
        return '/'
      } catch {
        return true
      }
    }
    return true
  }
  if (!auth.token) return { path: '/login', query: to.fullPath !== '/' ? { next: to.fullPath } : {} }
  if (!session.loaded) {
    try {
      await loadMe()
    } catch {
      return { path: '/login' }
    }
  }
  if (to.meta.role === 'super' && !isSuper.value) return '/'
  if (to.meta.role === 'manager' && !isManager.value) return '/'
  if (to.meta.perm && !isSuper.value && !can(...to.meta.perm)) return '/'
  // Un super-admin sans garage choisi va dans l'espace Mending.
  if (isSuper.value && to.meta.layout !== 'mending' && !hasGarage.value && to.matched.length && !to.path.startsWith('/mending')) {
    if (to.meta.title !== 'Page introuvable') return '/mending'
  }
  return true
})

router.afterEach((to) => {
  document.title = to.meta.title ? `${to.meta.title} · picstosell` : 'picstosell'
})

export default router
