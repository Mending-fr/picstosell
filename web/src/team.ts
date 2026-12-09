// Rôles et petits textes communs à la gestion des utilisateurs (garage et Mending).
import type { Perm, Role, VehicleType } from './types'

export const ROLE_LABEL: Record<Role, string> = {
  super_admin: 'Admin Mending',
  group_admin: 'Admin du groupe',
  manager: 'Responsable',
  declarant: 'Déclarant',
  counter: 'Compteur',
  photographer: 'Photographe',
}

export const ROLE_HELP: Record<Role, string> = {
  super_admin: "Accès à tout l'espace Mending et à tous les garages.",
  group_admin: 'Tous les garages du groupe, et les paramètres du groupe.',
  manager: 'Tout faire dans le garage : voitures, prix, site, demandes, équipe, inventaires.',
  declarant: "Compter, puis signaler les anomalies à la validation de l'inventaire.",
  counter: "Compter les véhicules avec l'appli (inventaire simple et complet).",
  photographer: "Ajouter des voitures, prendre les photos et faire l'inventaire simple.",
}

export const PERM_LABEL: Record<Perm, string> = {
  'inventory.simple': 'Faire un inventaire simple',
  'inventory.full.count': 'Compter dans un inventaire complet',
  'inventory.full.declare': 'Signaler les anomalies à la validation',
  'inventory.full.manage': 'Gérer et valider un inventaire complet',
  'vehicles.showroom': 'Ajouter ou retirer un véhicule du showroom',
  'vehicles.change_type': "Changer le type d'un véhicule (VN, VO, VR, VD)",
  'settings.locations': 'Gérer les lieux et les zones du garage',
  'settings.users': "Gérer l'équipe et ses droits",
  'settings.group': 'Gérer les paramètres du groupe',
}

export const TYPE_LABEL: Record<VehicleType, string> = {
  VN: 'Neuf (VN)',
  VO: 'Occasion (VO)',
  VR: 'Remplacement (VR)',
  VD: 'Démonstration (VD)',
}

export function since(iso: string | null | undefined): string {
  if (!iso) return 'Jamais connecté'
  const d = new Date(iso)
  const days = Math.floor((Date.now() - d.getTime()) / 86400000)
  if (days <= 0) return "Aujourd'hui"
  if (days === 1) return 'Hier'
  if (days < 30) return `Il y a ${days} jours`
  return d.toLocaleDateString('fr-FR')
}

export function until(iso: string): string {
  const days = Math.ceil((new Date(iso).getTime() - Date.now()) / 86400000)
  if (days <= 0) return 'Expirée'
  return days === 1 ? 'Expire demain' : `Expire dans ${days} jours`
}
