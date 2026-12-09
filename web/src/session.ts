// État partagé de la session : utilisateur, garage courant, compteurs de la barre latérale.
import { reactive, computed } from 'vue'
import { auth, get, post } from './api'
import type { AppContext, Garage, GarageSummary, MeResponse, Perm, User } from './types'

interface SessionState {
  user: User | null
  /** Garage complet de l'utilisateur, ou garage choisi par un super-admin. */
  garage: Garage | null
  garages: GarageSummary[]
  loaded: boolean
  /** Garage choisi par un super-admin (copie réactive de auth.garageId). */
  garageId: number | null
  /** Incrémenté à chaque changement de garage pour recharger la vue. */
  viewKey: number
  newLeads: number
  /** Voitures à vérifier, pour le compteur du menu. */
  toReview: number
  usage: { vehicles_month: number; quota: number; visible?: boolean } | null
  toast: { text: string; kind: 'ok' | 'error'; id: number } | null
  /** Activités ouvertes et droits de la personne dans le garage courant. */
  context: AppContext | null
  group: { id: number; name: string } | null
}

export const session = reactive<SessionState>({
  user: null,
  garage: null,
  garages: [],
  loaded: false,
  garageId: auth.garageId,
  viewKey: 0,
  newLeads: 0,
  toReview: 0,
  usage: null,
  toast: null,
  context: null,
  group: null,
})

export const isSuper = computed(() => session.user?.role === 'super_admin')
export const isManager = computed(() => ['manager', 'group_admin', 'super_admin'].includes(session.user?.role ?? ''))
export const isGroupAdmin = computed(() => session.user?.role === 'group_admin')

/** La personne a-t-elle ce droit dans le garage courant (activité ouverte comprise) ? */
export function can(...perms: Perm[]): boolean {
  const p = session.context?.permissions ?? []
  return perms.some((x) => p.includes(x))
}
export const isPhotographer = computed(() => session.user?.role === 'photographer')

/** Garage courant (résumé) pour le sélecteur. */
export const currentGarage = computed<GarageSummary | null>(() => {
  const id = session.garageId
  if (!id) return null
  return session.garages.find((g) => g.id === id) ?? null
})

export const hasGarage = computed(() => !!session.garageId && !!currentGarage.value)

export async function loadMe(): Promise<void> {
  const me = await get<MeResponse>('/me')
  session.user = me.user
  session.garages = me.garages
  session.group = me.group ?? null
  // Garage choisi précédemment : on vérifie qu'il est encore accessible.
  if (auth.garageId && !me.garages.some((g) => g.id === auth.garageId)) auth.setGarageId(null)
  if (me.user.role === 'super_admin') {
    session.garageId = auth.garageId
    session.garage = null
    if (auth.garageId) await loadGarage()
  } else {
    // Plusieurs garages (groupe, renfort) : le dernier choisi, sinon le garage de la personne.
    const id = auth.garageId ?? me.garage?.id ?? me.garages[0]?.id ?? null
    auth.setGarageId(id)
    session.garageId = id
    session.garage = me.garage && me.garage.id === id ? me.garage : null
    if (id && !session.garage && isManager.value) await loadGarage()
  }
  if (session.garageId) await loadContext()
  session.loaded = true
  refreshSidebar()
}

/** Droits et activités du garage courant. */
export async function loadContext(): Promise<void> {
  try {
    session.context = await get<AppContext>('/context')
  } catch {
    session.context = null
  }
}

/** Recharge la fiche complète du garage courant (super-admin). */
export async function loadGarage(): Promise<void> {
  try {
    session.garage = await get<Garage>('/garage')
  } catch {
    session.garage = null
  }
}

/** Compteurs de la barre latérale (demandes nouvelles, voitures du mois). */
export async function refreshSidebar(): Promise<void> {
  if (!session.user || !hasGarage.value) return
  try {
    const d = await get<{ usage: { vehicles_month: number; quota: number; visible?: boolean }; counts?: { to_review: number } }>('/dashboard')
    session.usage = d.usage
    session.toReview = d.counts?.to_review ?? 0
  } catch {
    /* sans importance */
  }
  if (isManager.value) {
    try {
      const l = await get<{ new_count: number }>('/leads?status=new')
      session.newLeads = l.new_count
    } catch {
      /* sans importance */
    }
  }
}

export async function refreshGarages(): Promise<void> {
  try {
    const me = await get<MeResponse>('/me')
    session.garages = me.garages
  } catch {
    /* garde l'ancienne liste */
  }
}

export async function switchGarage(id: number | null): Promise<void> {
  auth.setGarageId(id)
  session.garageId = id
  session.garage = null
  session.usage = null
  session.newLeads = 0
  session.toReview = 0
  session.context = null
  if (id) {
    if (isManager.value) await loadGarage()
    await loadContext()
    refreshSidebar()
  }
  session.viewKey++
}

/** Ouvre la session avec un jeton déjà obtenu (par exemple en acceptant une invitation). */
export async function startSession(token: string): Promise<void> {
  auth.setToken(token)
  await loadMe()
}

export async function login(email: string, password: string): Promise<void> {
  const r = await post<{ token: string; user: User }>('/auth/login', { email, password, device_name: 'web' })
  auth.setToken(r.token)
  await loadMe()
}

/** Ferme la session côté serveur ; l'appelant navigue vers /login puis appelle clearSession(). */
export async function logout(): Promise<void> {
  try {
    await post('/auth/logout')
  } catch {
    /* le jeton est peut-être déjà invalide */
  }
  auth.setToken(null)
}

export function clearSession() {
  auth.setToken(null)
  session.user = null
  session.garage = null
  session.garages = []
  session.context = null
  session.group = null
  session.loaded = false
}

let toastTimer: ReturnType<typeof setTimeout> | undefined
export function toast(text: string, kind: 'ok' | 'error' = 'ok') {
  session.toast = { text, kind, id: Date.now() }
  clearTimeout(toastTimer)
  toastTimer = setTimeout(() => (session.toast = null), kind === 'error' ? 6000 : 3500)
}
