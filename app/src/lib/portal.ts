/**
 * Where overlays (dialogs, popovers, menus, tooltips) render.
 *
 * Zipline's CSS only reaches elements inside #zipline-root and #zipline-portal
 * (see vite-plugin-wp-scope.ts). Base UI portals render into document.body by
 * default, so every `*.Portal` in src/components/ui must pass
 * `container={getPortalContainer()}`.
 */
export const ROOT_ID = "zipline-root"
export const PORTAL_ID = "zipline-portal"

export function getPortalContainer(): HTMLElement {
  let container = document.getElementById(PORTAL_ID)

  if (!container) {
    container = document.createElement("div")
    container.id = PORTAL_ID
    document.body.appendChild(container)
  }

  return container
}

/** The elements Zipline's styles and theme class apply to. */
export function getScopeElements(): HTMLElement[] {
  const root = document.getElementById(ROOT_ID)

  return root ? [root, getPortalContainer()] : [getPortalContainer()]
}
