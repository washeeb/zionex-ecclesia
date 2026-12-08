# Part 1c screens: decisions (2026-12-09)

- **Build folder `public/app-build`, address `/app`.** With the build in `public/app`, `php artisan serve` handed
  deep links such as `/app/setup` to the folder and answered 404. A different folder name keeps the address and lets
  the Laravel route answer every page.
- **Colours only in `theme.ts`.** A code-rules test fails on a hex colour anywhere else, and on `${` inside quotes,
  so a later restyle is one file and no style is sent as literal text.
- **Page edges:** the default body margin made the top bar stop short of the window edge and added an outer
  scrollbar; `index.html` removes it and the shell scrolls only the page area.
- **Tables on a phone:** columns overlapped at 375 px; cards now scroll sideways and wide lists keep a 600 px
  minimum. The audit trail hides raw ids (the names beside them carry the meaning) and fixes its column widths.
- **Dark mode:** the wine label under the church name was too dark on navy in dark mode; it uses the brand token,
  which the dark theme lightens.
