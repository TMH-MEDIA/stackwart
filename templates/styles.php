<style>
  body { font-family: -apple-system, Segoe UI, Roboto, sans-serif; margin: 2rem; color: #1a1a1a; background: #fafafa; }
  h1 { margin-bottom: 0.2rem; }
  h2 { margin-top: 2.5rem; border-bottom: 1px solid #ddd; padding-bottom: 0.3rem; }
  table { border-collapse: collapse; width: 100%; margin-top: 0.8rem; }
  th, td { text-align: left; padding: 0.5rem 0.7rem; border-bottom: 1px solid #eee; font-size: 0.92rem; }
  th { color: #555; font-weight: 600; white-space: nowrap; }
  .badge { display: inline-block; padding: 0.15rem 0.5rem; border-radius: 4px; font-size: 0.8rem; font-weight: 600; }
  .badge-ok { background: #e3f6e3; color: #1a7a1a; }
  .badge-update { background: #fff3cd; color: #8a6100; }
  .badge-error { background: #fde0e0; color: #a11; }
  .badge-monitor { background: #e0eefd; color: #1a5ba1; }
  .badge-neutral { background: #ececec; color: #555; }
  .bar { background: #e6e9ee; border-radius: 6px; height: 0.7rem; overflow: hidden; }
  .bar-fill { background: #2e7d32; height: 100%; border-radius: 6px; transition: width 1s ease; }
  .bar-active { background-image: linear-gradient(45deg, rgba(255,255,255,.25) 25%, transparent 25%, transparent 50%, rgba(255,255,255,.25) 50%, rgba(255,255,255,.25) 75%, transparent 75%); background-size: 1rem 1rem; animation: bar-move 1s linear infinite; background-color: #1a5ba1; }
  @keyframes bar-move { from { background-position: 0 0; } to { background-position: 1rem 0; } }
  .bar-item { min-width: 11rem; }
  .bar-note { margin-top: 0.25rem; }
  .queue-bar { margin: 0.8rem 0; padding: 0.7rem 1rem; background: #fff; border: 1px solid #e3e3e3; border-radius: 6px; }
  .queue-bar .bar { height: 1rem; margin-top: 0.4rem; }
  .queue-bar-text { font-size: 0.92rem; }
  @media (prefers-reduced-motion: reduce) { .bar-active { animation: none; } }
  button { cursor: pointer; padding: 0.3rem 0.8rem; border-radius: 4px; border: 1px solid #ccc; background: #fff; }
  button:hover { background: #f0f0f0; }
  .flash { padding: 0.7rem 1rem; border-radius: 6px; margin: 1rem 0; }
  .flash-ok { background: #e3f6e3; color: #1a7a1a; }
  .flash-error { background: #fde0e0; color: #a11; }
  .flash-info { background: #e0eefd; color: #1a5ba1; }
  .muted { color: #888; font-size: 0.85rem; }
  code { background: #eee; padding: 0.1rem 0.3rem; border-radius: 3px; font-size: 0.85rem; word-break: break-all; }
  .settings-table { width: auto; margin-bottom: 0.8rem; }
  .settings-table td { border-bottom: none; padding: 0.3rem 0.7rem 0.3rem 0; }
  .settings-form label { display: inline-block; margin-right: 1rem; font-size: 0.9rem; }
  .settings-form input[type="text"] { padding: 0.25rem 0.4rem; border: 1px solid #ccc; border-radius: 4px; }
  h3 { margin-top: 2rem; font-size: 1.05rem; }
  button[disabled] { opacity: 0.5; cursor: not-allowed; }
  details.hints { margin: 0.6rem 0 1rem; padding: 0.6rem 1rem; background: #fff; border: 1px solid #e3e3e3; border-radius: 6px; }
  details.hints summary { cursor: pointer; font-weight: 600; }
  details.fold > summary { cursor: pointer; }
  details.fold > summary .muted { margin-left: 0.6rem; }
  details.fold[open] > summary { margin-bottom: 0.4rem; }
  details.hints ol { margin: 0.3rem 0 0.8rem; padding-left: 1.4rem; line-height: 1.5; font-size: 0.92rem; }
  .inline-form { margin: 0.2rem 0 0.8rem; }
  .inline-form button { margin-left: 0.5rem; }
  select, textarea { padding: 0.25rem 0.4rem; border: 1px solid #ccc; border-radius: 4px; font: inherit; }
  textarea { font-family: ui-monospace, Consolas, monospace; font-size: 0.88rem; max-width: 100%; box-sizing: border-box; }
  header.brand { display: flex; align-items: center; gap: 1.5rem; background: #fff; border: 1px solid #e3e3e3; border-radius: 8px; padding: 0.5rem 1.2rem; flex-wrap: wrap; }
  header.brand img { height: 60px; width: auto; display: block; }
  header.brand > div { flex: 1 1 14rem; } /* the description wraps instead of pushing the links away */
  header.brand h1 { margin: 0; font-size: 1.6rem; }
  header.brand a.gear { font-weight: 600; text-decoration: none; color: #1a5ba1; white-space: nowrap; }
  header.brand a.gear:hover { text-decoration: underline; }
  header.brand p { margin: 0.1rem 0 0; }
  .plan-box { background: #fff; border: 1px solid #e3e3e3; border-radius: 8px; padding: 1rem 1.3rem; margin: 1rem 0; }
  .plan-pending { background: #fff8e1; border-color: #f0d98a; }
  .plan-allclear { background: #eef9ee; border-color: #bfe3bf; }
  .plan-box .lead { font-size: 1.25rem; font-weight: 600; margin: 0 0 0.4rem; }
  .plan-table { margin: 0.6rem 0 1rem; }
  .plan-table td { vertical-align: top; }
  .plan-table input[type="checkbox"] { width: 1.1rem; height: 1.1rem; }
  ul.activity { margin: 0.3rem 0; padding-left: 1.1rem; }
  .when label { display: inline-block; margin: 0 1.2rem 0.4rem 0; }
  button.primary { background: #1a5ba1; color: #fff; border-color: #1a5ba1; font-size: 1rem; padding: 0.55rem 1.4rem; }
  button.primary:hover { background: #164a85; }
  a.button { display: inline-block; text-decoration: none; padding: 0.3rem 0.8rem; border-radius: 4px; border: 1px solid #ccc; background: #fff; color: inherit; }
  a.button.primary { background: #1a5ba1; color: #fff; border-color: #1a5ba1; font-size: 1rem; padding: 0.55rem 1.4rem; }
  a.button.primary:hover { background: #164a85; }
  button.primary[disabled] { background: #9db7d1; border-color: #9db7d1; }
  .table-wrap { overflow-x: auto; max-width: 100%; }
  td, th, .muted, .flash { overflow-wrap: anywhere; }
  .statusbar { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 1rem; margin: 1.2rem 0 0.4rem; }
  a.stat-card { display: block; background: #fff; border: 1px solid #e3e3e3; border-left: 6px solid #aaa; border-radius: 8px; padding: 0.8rem 1.1rem; color: inherit; text-decoration: none; }
  a.stat-card:hover { background: #f5f9ff; }
  .stat-card .label { display: block; font-size: 0.85rem; color: #666; }
  .stat-card .value { display: block; font-size: 1.3rem; font-weight: 600; margin: 0.15rem 0; }
  .stat-card .sub { display: block; font-size: 0.85rem; color: #666; min-height: 1.2em; }
  .stat-card .cta { display: block; margin-top: 0.3rem; font-size: 0.85rem; font-weight: 600; color: #1a5ba1; }
  .stat-ok { border-left-color: #4caf50 !important; }
  .stat-update { border-left-color: #e6b800 !important; }
  .stat-error { border-left-color: #d33 !important; }
  .stat-neutral { border-left-color: #aaa !important; }
  .toolbar { display: flex; flex-wrap: wrap; gap: 0.2rem 1.5rem; align-items: center; margin: 0.6rem 0; }
  button.small { font-size: 0.85rem; padding: 0.25rem 0.8rem; }
  button.subtle { color: #666; font-size: 0.85rem; padding: 0.2rem 0.6rem; background: transparent; }
  ul.manual { padding-left: 1.1rem; }
  ul.manual li { margin-bottom: 1rem; }
  ul.manual li.manual-info { background: #e0eefd; border-radius: 6px; padding: 0.4rem 0.8rem; list-style-position: inside; }
  ul.manual p { margin: 0.3rem 0; }
  details.tech summary { cursor: pointer; font-size: 0.85rem; color: #666; }
  @media (max-width: 800px) {
    body { margin: 0.8rem; }
    .statusbar { grid-template-columns: 1fr; }
    header.brand { gap: 0.8rem; }
    .plan-box { padding: 0.8rem; }
    th, td { padding: 0.4rem 0.4rem; }
  }
  details.expert { margin-top: 2.5rem; border-top: 2px solid #ddd; padding-top: 0.6rem; }
  details.expert > summary { cursor: pointer; font-size: 1.1rem; font-weight: 600; padding: 0.4rem 0; }
  .wizard { max-width: 48rem; margin: 0 auto; }
  .wizard h2 { margin-top: 1.5rem; }
  .progress { height: 8px; background: #e3e3e3; border-radius: 4px; margin: 0.8rem 0 1rem; overflow: hidden; }
  .progress span { display: block; height: 100%; background: #1a5ba1; }
  label.choice { display: flex; gap: 0.7rem; align-items: flex-start; padding: 0.6rem 0.8rem; margin: 0.4rem 0; border: 1px solid #e3e3e3; border-radius: 6px; background: #fcfcfc; cursor: pointer; }
  label.choice input { margin-top: 0.3rem; }
  .model-list label { display: block; padding: 0.2rem 0; }
  .wizard-nav { margin: 1rem 0 0.4rem; display: flex; flex-wrap: wrap; gap: 0.6rem; align-items: center; }
  .wizard-footer { display: flex; justify-content: space-between; margin-top: 1.5rem; }
  .wizard-quit { margin-top: 1rem; }
  button.big { font-size: 1.15rem; padding: 0.8rem 1.8rem; }
  a.button { display: inline-block; padding: 0.55rem 1.4rem; border-radius: 4px; border: 1px solid #ccc; text-decoration: none; color: #1a1a1a; background: #fff; }
  a.button.primary { background: #1a5ba1; color: #fff; border-color: #1a5ba1; }
  .wizard details.plan-box summary { cursor: pointer; }
</style>
