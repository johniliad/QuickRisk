/**
 * Minimal HTML start-tag scanner.
 *
 * Build-time tooling has to find `<script>` and `<link>` start tags in the HTML that Vite just
 * emitted, without a DOM and without adding a parser dependency. A regular expression such as
 * /<(script|link)\b[^>]*>/ is not a correct way to do that: it stops at the first '>' anywhere
 * inside the tag, so an attribute value that contains '>' (a data URI, a query string) truncates
 * the match and a transform inserts markup in the wrong place. CodeQL reports that pattern class as
 * "Bad HTML filtering regexp" (js/bad-html-filtering-regexp).
 *
 * This scanner reads only what build tooling needs — the name, the raw attribute text and the span
 * — and deliberately does not pretend to construct a DOM. It skips comments, doctypes, processing
 * instructions and end tags, and it honours both quote styles while looking for the closing '>'.
 */

export interface HtmlStartTag {
  /** Lower-case tag name. */
  readonly name: string;
  /** Raw attribute text between the tag name and the closing '>'. */
  readonly attributes: string;
  /** Index of the opening '<'. */
  readonly start: number;
  /** Index just past the closing '>'. */
  readonly end: number;
}

const isNameCharacter = (character: string): boolean => /[A-Za-z0-9:-]/.test(character);

/** Finds every start tag whose lower-cased name is in `names`, in document order. */
export function findStartTags(html: string, names: readonly string[]): HtmlStartTag[] {
  const wanted = new Set(names.map((name) => name.toLowerCase()));
  const tags: HtmlStartTag[] = [];
  let index = 0;

  while (index < html.length) {
    const open = html.indexOf('<', index);
    if (open === -1) {
      break;
    }
    if (html.startsWith('<!--', open)) {
      const close = html.indexOf('-->', open + 4);
      index = close === -1 ? html.length : close + 3;
      continue;
    }
    if (html.startsWith('<!', open) || html.startsWith('<?', open) || html.startsWith('</', open)) {
      const close = html.indexOf('>', open + 2);
      index = close === -1 ? html.length : close + 1;
      continue;
    }

    let cursor = open + 1;
    while (cursor < html.length && isNameCharacter(html.charAt(cursor))) {
      cursor += 1;
    }
    const name = html.slice(open + 1, cursor).toLowerCase();

    let quote: string | null = null;
    let scan = cursor;
    while (scan < html.length) {
      const character = html.charAt(scan);
      if (quote === null) {
        if (character === '>') {
          break;
        }
        if (character === '"' || character === "'") {
          quote = character;
        }
      } else if (character === quote) {
        quote = null;
      }
      scan += 1;
    }
    if (scan >= html.length) {
      break;
    }

    if (wanted.has(name)) {
      tags.push({ name, attributes: html.slice(cursor, scan), start: open, end: scan + 1 });
    }
    index = scan + 1;
  }

  return tags;
}
