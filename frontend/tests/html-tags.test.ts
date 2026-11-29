import { describe, expect, it } from 'vitest';
import { findStartTags } from '../shared/htmlTags';

const attributes = (html: string, names: readonly string[] = ['script', 'link']): string[] =>
  findStartTags(html, names).map((tag) => tag.attributes.trim());

describe('findStartTags', () => {
  it('finds script and link start tags and ignores other elements', () => {
    const html =
      '<!doctype html><html><head><link rel="stylesheet" href="/s.css"><meta charset="utf-8">' +
      '</head><body><div data-x="1"></div><script type="module" src="/a.js"></script></body></html>';

    expect(attributes(html)).toEqual(['rel="stylesheet" href="/s.css"', 'type="module" src="/a.js"']);
  });

  it('reads a tag whose attribute value contains ">", which a tag regex truncates', () => {
    // This is the case CodeQL's js/bad-html-filtering-regexp is about: /<(script|link)\b[^>]*>/
    // stops at the ">" inside the value, so the SRI plugin would splice an integrity attribute into
    // the middle of the tag and corrupt the document.
    const html = '<script data-inline="a>b" src="/b.js"></script>';
    const [tag] = findStartTags(html, ['script']);

    expect(tag?.attributes.trim()).toBe('data-inline="a>b" src="/b.js"');
    expect(html.slice(tag!.start, tag!.end)).toBe('<script data-inline="a>b" src="/b.js">');
  });

  it('skips comments, doctypes, processing instructions and end tags', () => {
    const html =
      '<!-- <script src="/hidden.js"> --><!doctype html><?xml version="1.0"?>' +
      '</script><script src="/real.js"></script>';

    expect(attributes(html)).toEqual(['src="/real.js"']);
  });

  it('matches tag names case-insensitively and reports them lower-cased', () => {
    const tags = findStartTags('<SCRIPT SRC="/upper.js"></SCRIPT>', ['script']);

    expect(tags).toHaveLength(1);
    expect(tags[0]?.name).toBe('script');
    expect(tags[0]?.attributes.trim()).toBe('SRC="/upper.js"');
  });

  it('accepts single-quoted and unquoted attribute values', () => {
    const html = "<script src='/single.js' data-flag></script><link href=/plain.css rel=stylesheet>";

    expect(attributes(html)).toEqual(["src='/single.js' data-flag", 'href=/plain.css rel=stylesheet']);
  });

  it('returns spans that splice cleanly without disturbing the surrounding markup', () => {
    const html = '<p>a</p><script src="/x.js"></script><p>b</p>';
    const [tag] = findStartTags(html, ['script']);
    const rebuilt =
      html.slice(0, tag!.start) + '<script src="/x.js" integrity="sha384-x">' + html.slice(tag!.end);

    expect(rebuilt).toBe('<p>a</p><script src="/x.js" integrity="sha384-x"></script><p>b</p>');
  });

  it('does not invent a tag from an unterminated one', () => {
    expect(findStartTags('<script src="/x.js"', ['script'])).toEqual([]);
    expect(findStartTags('<script src="/x.js">', ['link'])).toEqual([]);
  });
});
