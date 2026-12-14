# Translations

ServerOS speaks English, Spanish, German, Hindi, Korean and Simplified Chinese (`locales` in `config/app.php`).
English is the source: every other language lives in `lang/{code}.json`,
keyed by the English text. A string with no translation shows in English.

## Writing a translatable string

- **Vue:** `{{ $t('Machines') }}` in templates, `trans('Machines')`
  (from `laravel-vue-i18n`) in scripts.
- **PHP (toasts, validation, emails):** `__('Machines')`.

Placeholders use Laravel's `:name` form: `$t('Ask :name about ServerOS', { name })`.
Keep keys as whole sentences, so translators see the full thought.

## Adding the translations

Add the English key with its translation to `lang/es.json`, `lang/de.json`,
`lang/hi.json`, `lang/ko.json` and `lang/zh-CN.json`, anywhere in the file, then run
`composer lang:sort`. The files are kept in one order so two pull requests
that add strings rarely touch the same lines, and a test fails when a file is
out of order.

If a merge or rebase still conflicts in these files, run `composer lang:merge`
while the conflict is open. It keeps both sides' strings, takes yours where
the two disagree, and marks the files resolved. Check afterwards that a string
`main` removed on purpose hasn't come back.

Spanish uses "tú", like
the panel's casual English. German uses "Sie", which German speakers expect
from tools like this. Hindi uses "आप" and writes everyday tech words the way
Indian developers say them (सर्वर, ऐप, डिप्लॉय), keeping product names, code
and `:placeholders` in English. Korean (`ko`) uses 해요체 for sentences and
noun phrases for labels and buttons, keeps product names, code and
`:placeholders` in English, and writes everyday tech words the way Korean
developers do (서버, 앱, 배포, 백업). Simplified Chinese (`zh-CN`) uses 你 for the
reader, keeps product names, code and `:placeholders` in English, and prefers
common mainland technical wording (服务器, 应用, 部署). Machine drafts are fine
to start; have a native speaker check the pages people see most.

Strings that are not translated at all, because they are written into a
template or PHP rather than looked up, are listed in `UNTRANSLATED.md`.

Laravel's own messages (validation, passwords, sign-in) come from
`laravel-lang`: `lang/{code}/*.php` and its keys in the JSON files. Update
them with `php artisan lang:update`, then run `composer lang:sort`.

## How the language is chosen

`SetLocale`: the signed-in person's choice (`users.locale`), then the
`locale` cookie, then the browser's languages, then English. People switch in
the account menu, which posts to `/locale`.

The MCP tool descriptions stay in English.
