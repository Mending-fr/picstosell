// Fenêtre de confirmation de l'application, à la place de window.confirm.
// const ok = await askConfirm({ title: 'Donner l'accès ?', message: '…', confirm: 'Donner l'accès' })
import { reactive } from 'vue'

export interface ConfirmOptions {
  title: string
  /** Phrase d'introduction. */
  message?: string
  /** Noms mis en avant (personnes, garages…), affichés en pastilles. */
  subjects?: string[]
  /** Conséquences, en liste à puces. */
  points?: string[]
  /** Libellé du bouton de confirmation. */
  confirm?: string
  danger?: boolean
}

export const confirmState = reactive<{ open: ConfirmOptions | null; resolve: ((ok: boolean) => void) | null }>({ open: null, resolve: null })

export function askConfirm(o: ConfirmOptions): Promise<boolean> {
  confirmState.resolve?.(false)
  return new Promise((resolve) => {
    confirmState.open = o
    confirmState.resolve = resolve
  })
}

export function answerConfirm(ok: boolean) {
  const r = confirmState.resolve
  confirmState.open = null
  confirmState.resolve = null
  r?.(ok)
}
