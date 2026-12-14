# Untranslated strings left for a follow-up

The Korean translation covers every key in `lang/ko.json`. The strings below are not keys, so they stay English in every language. They are kept here, next to the translations, so a pull request can mention them.

## 1. Literal text in Vue templates

No `$t()`/`trans()` call. Some are external UI labels (Entra, SCIM) or code placeholders that should stay English; the rest should be wrapped and added to the locale files.

resources/js/components/workspace/ScimProvisioning.vue

- 414 text "SCIM connector base URL"
- 417 text "Unique identifier field for users"
- 424 text "Push New Users"
- 425 text "Push Profile Updates"
- 427 text "Push Groups"
- 429 text "HTTP Header"
- 438 text "Create Users"
- 439 text "Update User Attributes"
- 441 text "Deactivate Users"
- 458 text "Enterprise applications"
- 460 text "Create your own application"
- 471 text "Tenant URL"
- 473 text "Secret Token"

resources/js/components/apps/AppLoadBalancer.vue

- 699 @placeholder "-----BEGIN CERTIFICATE-----"
- 711 @placeholder "-----BEGIN PRIVATE KEY-----"

resources/js/components/ui/sidebar/SidebarRail.vue

- 17 @aria-label "Toggle Sidebar"
- 19 @title "Toggle Sidebar"

resources/js/layouts/AdminLayout.vue

- 378 text "Your workspace"
- 241 @aria-label "Search admin pages"

resources/js/components/machines/AppSiteDialog.vue

- 259 text "Back soon"

resources/js/components/machines/FileBrowser.vue

- 1022 @aria-label "File contents"

resources/js/components/machines/MachineConsole.vue

- 465 text "ls -la"

resources/js/components/machines/MachineOverview.vue

- 868 text "0 ? 'sm:pl-4' : '', index"

resources/js/components/machines/MachineUpdatesTab.vue

- 380 @placeholder "postgresql.service, docker.service"

resources/js/components/machines/UpdatesDialog.vue

- 732 text "sudo serverosd update"

resources/js/components/ui/sidebar/Sidebar.vue

- 46 text "Displays the mobile sidebar."

resources/js/components/ui/sidebar/SidebarTrigger.vue

- 26 text "Toggle sidebar"

resources/js/components/workflows/AgentSettings.vue

- 385 @placeholder "api.example.com, *.example.com"

resources/js/components/workflows/NodePanel.vue

- 220 @placeholder "What this step is for"

resources/js/components/workspace/SsoConnectionDialog.vue

- 848 @placeholder "-----BEGIN CERTIFICATE-----"

resources/js/pages/workspace/settings/GitHubApp.vue

- 594 @placeholder "-----BEGIN RSA PRIVATE KEY-----"

resources/js/pages/workspace/settings/MachinePolicies.vue

- 505 @placeholder "postgresql.service, docker.service"

resources/js/pages/workspace/settings/StatusPage.vue

- 567 @placeholder "Nothing to say right now."

## 2. Hardcoded outside templates

- `resources/js/components/AuthDivider.vue:2` — the default `label = 'or'` is the divider between sign-in options.
- `resources/js/components/ui/dialog/DialogContent.vue:49` — `<span class="sr-only">Close</span>` is the dialog close button's accessible name.
- `resources/js/layouts/AdminLayout.vue:186,190,261` — `ServerOS`, `Admin`, `Category` are literal labels.
- `app/Http/Controllers/GitHubConnectionController.php:45` — `->with('status', 'Connect GitHub from a workspace…')`.
- `app/Http/Controllers/GitHubAppSetupController.php:129` — `->with('status', 'That GitHub App setup link has expired…')`.
- `app/Http/Controllers/AppDeployController.php:257` — `abort(404, 'This app wasn’t deployed by ServerOS.')`.
- `app/Support/Backups/BackupDestinations.php:56` — `withMessages(['endpoint' => 'Use the storage endpoint\'s host…'])`.

## 3. Notes for a pull request

- 355 keys used with `$t()` were missing from every locale file (45 files under `resources/js`), so they rendered English in all languages. They are now in `lang/ko.json` in Korean, and in the other locale files with the English source text until a translator fills them in.
- The literal strings above were not changed: wrapping them needs a key in every locale, which is a separate change.
- `vendor/serveroshq/*` extension slots are outside this repository and were not scanned.

## 4. English time units built at runtime

These helpers return English units (`min`, `s`, `h`, `d`, `ago`) with a template literal instead of `trans()`, so the unit stays English in every language when the value lands in a translated sentence. Sizes (`GB`, `MB`, `KB`, `TB`) and `ms` are left alone: they are the same in Korean.

- `resources/js/components/monitors/monitors.ts:61` — `every()` returns `1 min` / `30 s`.
    - `resources/js/pages/workspace/Monitors.vue:563` — the empty state reads "ServerOS가 1 min마다 확인하고…".
    - `resources/js/pages/workspace/Monitors.vue:995` — `$t('every :value')` reads "1 min마다".
    - `resources/js/components/monitors/MonitorDialog.vue:282` — shown as is.
- `resources/js/components/monitors/monitors.ts:75` — `ms()` returns `1.2 s` once it is over 1000 ms.
    - `resources/js/components/monitors/ResponseChart.vue:134,206`
    - `resources/js/components/service/ServiceUsage.vue:74`
- `resources/js/components/agents/agentTasks.ts:188` — `duration()` returns `5m 30s`.
    - `resources/js/components/agents/AgentActivity.vue:108`
- `resources/js/components/agents/agentTasks.ts:243` — `since()` returns `5m`, `3h`, `2d`.
    - `resources/js/components/agents/AgentsSidebar.vue:360`
    - `resources/js/components/agents/AgentTaskSheet.vue:141`
- `resources/js/components/agents/AgentsSidebar.vue:116` — the running task chip builds `5m`, `3h`, `2d`.
- `resources/js/components/home/HomeIssues.vue:71` — `since()` returns `5 min`, `2 h`, `1 d`.
    - `resources/js/components/home/HomeIssues.vue:126`
- `resources/js/components/workflows/NodePanel.vue:110` — `seconds()` returns `30 s`, `2 min 5 s`.
    - `resources/js/components/workflows/NodePanel.vue:352`
- `resources/js/pages/workspace/WorkflowEditor.vue:504` — `took()` returns `5m 30s`.
    - `resources/js/pages/workspace/WorkflowEditor.vue:745` — `$t('took :time')`.
    - `resources/js/pages/workspace/WorkflowEditor.vue:960` — `$t(':when · took :time · …')`.
- `resources/js/components/deploy/DeployFollow.vue:219` — `took()` returns `5m 30s`.
    - `resources/js/components/deploy/DeployFollow.vue:256`
- `resources/js/pages/status/Show.vue:235` — `duration()` returns `2 h 5 min`.
    - `resources/js/pages/status/Show.vue:892` — `$t('was down for :duration')`.
- `resources/js/components/apps/appTypes.ts:274` — `seconds()` returns `5m 30s`, `1h 5m`.
    - `resources/js/components/apps/AppDeployHistory.vue:270`
- `resources/js/components/machines/serviceFormat.ts:58` — `uptime()` returns `2d 3h`.
    - `resources/js/components/machines/ServiceRow.vue:173`
    - `resources/js/components/machines/ServiceGroupRow.vue:302`
- `resources/js/pages/workspace/Machines.vue:628` and `resources/js/pages/workspace/Services.vue:429` — the `ago` column builds `5m`, `2h`.
- `resources/js/components/status/status.ts:109` — `timeAgo()` returns `3 h ago`, `2 d ago`.
    - `resources/js/pages/status/Show.vue:275`
    - `resources/js/pages/status/Embed.vue:107`
- `resources/js/components/monitors/monitors.ts:97` — `duration()` returns `5 min`, `2 h 5 min`; only reached from `ago()`, which nothing imports right now.
