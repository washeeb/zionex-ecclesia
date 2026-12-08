import { createDarkTheme, createLightTheme, type BrandVariants, type Theme } from '@fluentui/react-components'

// Ecclesia's colours (owner, 2026-12-09): royal wine with gold highlights, on the ZionEX navy.
export const colours = { navy: '#031E4C', wine: '#9F1239', gold: '#C9A227', goldText: '#7A5F0E' }

const wine: BrandVariants = {
  10: '#160106', 20: '#28030C', 30: '#3D0513', 40: '#52071A', 50: '#670921', 60: '#7C0C29', 70: '#8E0F31', 80: '#9F1239',
  90: '#B01C45', 100: '#C02B53', 110: '#CE4065', 120: '#DA5A7A', 130: '#E47791', 140: '#EC96AA', 150: '#F4B7C5', 160: '#FAD9E1',
}

export const lightTheme: Theme = createLightTheme(wine)
export const darkTheme: Theme = { ...createDarkTheme(wine), colorBrandForeground1: wine[130], colorBrandForeground2: wine[140] }
