/**
 * Data that wp-admin hands to the app (see src/Admin/AdminPage.php).
 */
export type ZiplineConfig = {
  version: string
  restUrl: string
  nonce: string
  adminUrl: string
  /** Login screen that returns to Zipline (used after an import). */
  loginUrl: string
  site: {
    name: string
    url: string
  }
}

declare global {
  interface Window {
    ziplineAdmin?: ZiplineConfig
  }
}

// Used by `npm run dev`, where the app runs outside WordPress.
const PREVIEW_CONFIG: ZiplineConfig = {
  version: "dev",
  restUrl: "/wp-json/zipline/v1/",
  nonce: "",
  adminUrl: "/wp-admin/",
  loginUrl: "/wp-login.php",
  site: {
    name: "Local preview",
    url: window.location.origin,
  },
}

export const config: ZiplineConfig = window.ziplineAdmin ?? PREVIEW_CONFIG

export const AUTHOR = {
  name: "Towfique Elahe",
  url: "https://towfiqueelahe.com",
} as const
