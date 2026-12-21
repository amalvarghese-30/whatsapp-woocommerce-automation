<?php

declare(strict_types=1);

namespace App\Webhook;

/**
 * The hosted category picker: a searchable list of every category in the
 * store, served as one self-contained page (no CDN, no build step, no
 * framework). Every option is a submit button, so the page still works with
 * JavaScript disabled — the script only filters the list as you type.
 */
final class PickerPage
{
    /**
     * @param array<int, array{id: int, name: string, label: string, parent_label: string, depth: int, root: string, children: int}> $options
     * @param int|null $suggested id of the matcher's best guess, shown first
     */
    public static function render(array $options, string $action, ?int $suggested = null): string
    {
        $t = static fn (string $key): string => self::copy($key);
        $total = count($options);
        $suggestedOption = null;
        foreach ($options as $option) {
            if ($suggested !== null && $option['id'] === $suggested) {
                $suggestedOption = $option;
                break;
            }
        }

        $groups = [];
        foreach ($options as $option) {
            if ($suggested !== null && $option['id'] === $suggested) {
                // Shown in its own block at the top; listing it twice would
                // make the same id appear as two different buttons.
                continue;
            }
            $groups[$option['root']][] = $option;
        }
        ksort($groups);

        $rows = '';
        $index = 0;
        if ($suggestedOption !== null) {
            $rows .= self::group($t('suggested'), [$suggestedOption], true, $index++, $t('suggested'));
        }
        foreach ($groups as $root => $items) {
            $rows .= self::group((string) $root, $items, false, $index++);
        }

        $action = htmlspecialchars($action, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $heading = $t('heading');
        $intro = str_replace('{count}', (string) $total, $t('intro'));
        $searchLabel = $t('search_label');
        $searchPlaceholder = $t('search_placeholder');
        $none = $t('none');
        $noneHint = $t('none_hint');
        $empty = $t('empty');

        return self::shell($heading, <<<HTML
            <header class="top">
              <h1>{$heading}</h1>
              <p class="sub">{$intro}</p>
            </header>

            <div class="searchbar">
              <label class="label" for="q">{$searchLabel}</label>
              <input id="q" name="q" type="search" inputmode="search" enterkeyhint="search"
                     placeholder="{$searchPlaceholder}" aria-describedby="count" autofocus>
              <p class="count" id="count" aria-live="polite"></p>
            </div>

            <form method="post" action="{$action}" id="pick" autocomplete="off">
              <div class="list" id="list">
                {$rows}
                <p class="empty" id="empty" hidden>{$empty}</p>
              </div>

              <div class="foot">
                <button class="none" type="submit" name="category_id" value="none">
                  <span class="n">{$none}</span>
                  <span class="p">{$noneHint}</span>
                </button>
              </div>
            </form>

            <script>
            (function () {
              var q = document.getElementById('q');
              var list = document.getElementById('list');
              var empty = document.getElementById('empty');
              var count = document.getElementById('count');
              var options = Array.prototype.slice.call(list.querySelectorAll('.opt'));
              var groups = Array.prototype.slice.call(list.querySelectorAll('.grp'));
              var total = options.length;

              function norm(s) {
                return s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
              }

              options.forEach(function (el) {
                el.dataset.k = norm(el.dataset.k || '');
              });

              function apply() {
                var term = norm(q.value.trim());
                var shown = 0;
                options.forEach(function (el) {
                  var hit = term === '' || el.dataset.k.indexOf(term) !== -1;
                  el.hidden = !hit;
                  if (hit) { shown++; }
                });
                groups.forEach(function (g) {
                  var any = Array.prototype.some.call(
                    list.querySelectorAll('[data-group="' + g.dataset.group + '"] .opt'),
                    function (el) { return !el.hidden; }
                  );
                  g.hidden = !any;
                });
                empty.hidden = shown !== 0;
                count.textContent = term === '' ? '' : shown + ' / ' + total;
              }

              q.addEventListener('input', apply);

              // Enter must never submit the form: the first submit button in
              // the DOM would win, which is not the option the operator means.
              q.addEventListener('keydown', function (e) {
                if (e.key !== 'Enter') { return; }
                e.preventDefault();
                var visible = options.filter(function (el) { return !el.hidden; });
                if (visible.length === 1) { visible[0].click(); }
              });

              document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && document.activeElement === q) {
                  q.value = '';
                  apply();
                }
              });
            }());
            </script>
            HTML);
    }

    public static function notice(string $title, string $body): string
    {
        $title = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $body = htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $back = htmlspecialchars(self::copy('back'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return self::shell($title, <<<HTML
            <main class="note">
              <h1>{$title}</h1>
              <p>{$body}</p>
              <p class="hint">{$back}</p>
            </main>
            HTML);
    }

    /**
     * Public copy for the picker page, with {placeholders} substituted.
     *
     * @param array<string, string> $vars
     */
    public static function text(string $key, array $vars = []): string
    {
        $out = self::copy($key);
        foreach ($vars as $name => $value) {
            $out = str_replace('{' . $name . '}', (string) $value, $out);
        }

        return $out;
    }

    /**
     * @param array<int, array{id: int, name: string, label: string, parent_label: string, depth: int, root: string, children: int}> $items
     */
    private static function group(string $title, array $items, bool $suggested, int $index, string $chip = ''): string
    {
        $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $key = 'g' . $index;
        $class = $suggested ? 'grp grp--suggested' : 'grp';
        $safeChip = htmlspecialchars($chip, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $body = '';

        foreach ($items as $item) {
            $id = (int) $item['id'];
            $name = htmlspecialchars($item['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $parent = htmlspecialchars($item['parent_label'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $k = htmlspecialchars(mb_strtolower($item['label']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $badge = $suggested ? '<span class="chip">' . $safeChip . '</span>' : '';
            $sub = $parent !== '' ? '<span class="p">' . $parent . '</span>' : '<span class="p">Top level</span>';
            $body .= <<<HTML
                <button class="opt" type="submit" name="category_id" value="{$id}" data-k="{$k}" data-group="{$key}">
                  <span class="t"><span class="n">{$name}</span>{$badge}</span>
                  {$sub}
                </button>
                HTML;
        }

        return <<<HTML
            <section class="{$class}" data-group="{$key}">
              <h2>{$safeTitle}</h2>
              {$body}
            </section>
            HTML;
    }

    private static function shell(string $title, string $body): string
    {
        $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
            <meta name="robots" content="noindex, nofollow">
            <title>{$safeTitle}</title>
            <style>
            :root {
              /* One primary. Everything tinted derives from it. */
              --accent: #14532d;
              --accent-soft: #e8f0e9;
              --ink: #16181a;
              --muted: #5f6368;
              --line: #e2e0dc;
              --line-strong: #c9c6c0;
              --bg: #f6f5f2;
              --card: #ffffff;
              --press: #f0efe9;

              --fs-100: 12px;
              --fs-200: 13px;
              --fs-300: 14px;
              --fs-400: 16px;
              --fs-600: 21px;

              --space-1: 2px;
              --space-2: 4px;
              --space-3: 8px;
              --space-4: 12px;
              --space-5: 16px;
              --space-6: 20px;
              --space-7: 24px;

              --radius: 10px;
              --ring: 3px solid var(--accent);
            }
            * { box-sizing: border-box; }
            html { -webkit-text-size-adjust: 100%; }
            body {
              margin: 0;
              background: var(--bg);
              color: var(--ink);
              font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
              font-size: var(--fs-400);
              line-height: 1.45;
              padding-bottom: env(safe-area-inset-bottom);
            }
            .top { padding: var(--space-6) var(--space-5) var(--space-3); }
            h1 { margin: 0 0 var(--space-2); font-size: var(--fs-600); line-height: 1.2; letter-spacing: -0.01em; }
            .sub { margin: 0; color: var(--muted); font-size: var(--fs-300); }
            form { display: block; }
            .searchbar {
              position: sticky; top: 0; z-index: 5;
              background: var(--bg);
              padding: var(--space-4) var(--space-5) var(--space-3);
              border-bottom: 1px solid var(--line);
            }
            .label { display: block; margin: 0 0 var(--space-3); font-size: var(--fs-200); font-weight: 600; color: var(--ink); }
            input[type="search"] {
              width: 100%;
              padding: var(--space-4);
              font-size: var(--fs-400);
              font-family: inherit;
              color: var(--ink);
              background: var(--card);
              border: 1px solid var(--muted);
              border-radius: var(--radius);
              appearance: none;
            }
            input[type="search"]:focus { border-color: var(--accent); outline: var(--ring); outline-offset: 1px; }
            .count { margin: var(--space-3) 0 0; min-height: 16px; font-size: var(--fs-100); color: var(--muted); }
            .list { padding: var(--space-3) var(--space-4) var(--space-4); }
            .grp { margin: 0; padding: 0; }
            .grp h2 {
              margin: var(--space-4) var(--space-3) var(--space-3);
              font-size: var(--fs-200);
              font-weight: 600;
              letter-spacing: 0.01em;
              color: var(--muted);
            }
            .grp--suggested {
              background: var(--accent-soft);
              border-radius: var(--radius);
              padding: var(--space-1) var(--space-3) var(--space-3);
              margin-bottom: var(--space-4);
            }
            .grp--suggested h2 { color: var(--accent); }
            .opt, .none {
              display: flex; flex-direction: column; gap: var(--space-1);
              width: 100%;
              min-height: 52px;
              padding: var(--space-3) var(--space-4);
              margin: 0 0 var(--space-1);
              text-align: left;
              font-family: inherit;
              font-size: var(--fs-400);
              color: var(--ink);
              background: var(--card);
              border: 1px solid var(--line);
              border-radius: var(--radius);
              cursor: pointer;
              appearance: none;
            }
            .opt:hover, .none:hover { border-color: var(--line-strong); }
            .opt:active, .none:active { background: var(--press); }
            .opt:focus-visible, .none:focus-visible { outline: var(--ring); outline-offset: 1px; }
            .t { display: flex; align-items: center; gap: var(--space-3); }
            .n { font-size: var(--fs-400); font-weight: 600; }
            .p { font-size: var(--fs-200); color: var(--muted); }
            .chip {
              font-size: var(--fs-100); font-weight: 600; letter-spacing: 0.01em;
              color: var(--accent); background: var(--card);
              padding: var(--space-1) var(--space-3); border-radius: 999px;
            }
            .foot { padding: var(--space-2) var(--space-5) var(--space-7); }
            .none { background: transparent; border: 1px dashed var(--line-strong); }
            .empty { padding: var(--space-6) var(--space-3); color: var(--muted); font-size: var(--fs-300); }
            .note { padding: var(--space-7) var(--space-6); max-width: 34rem; margin: 0 auto; }
            .note h1 { font-size: var(--fs-600); }
            .note p { font-size: var(--fs-300); color: var(--ink); }
            .note .hint { margin-top: var(--space-7); color: var(--muted); font-size: var(--fs-200); }
            .opt[hidden], .grp[hidden], .empty[hidden] { display: none; }
            </style>
            </head>
            <body>
            {$body}
            </body>
            </html>
            HTML;
    }

    private static function copy(string $key): string
    {
        $en = [
            'heading' => 'Pick a category',
            'intro' => '{count} categories from your store. Search, or scroll and tap.',
            'search_label' => 'Search categories',
            'search_placeholder' => 'Search — e.g. jacket, chair, saree',
            'suggested' => 'Suggested',
            'none' => 'No category',
            'none_hint' => 'Continue without attaching one',
            'empty' => 'Nothing matches that search. Try a shorter word.',
            'back' => 'Go back to WhatsApp to continue.',
            'applied' => 'Category set',
            'applied_body' => '“{label}” is attached. Return to WhatsApp to see the preview.',
            'skipped' => 'No category',
            'skipped_body' => 'The product will continue without a category. Return to WhatsApp to see the preview.',
            'invalid' => 'This link is not valid',
            'invalid_body' => 'Open the newest link from the chat, or reply PICK to get a fresh one.',
            'expired' => 'This link has expired',
            'expired_body' => 'Reply PICK in WhatsApp and I will send a new one.',
            'stale' => 'This product has moved on',
            'stale_body' => 'The preview was already sent, or the product was saved, after this page loaded. Open the newest link from the chat.',
            'unknown_category' => 'That category no longer exists',
            'unknown_category_body' => 'It was removed from the store after this page loaded. Open the picker again.',
        ];

        return $en[$key] ?? $key;
    }
}
