import { describe, it, expect } from 'vitest';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join } from 'node:path';
import en from '@/i18n/en.js';
import sq from '@/i18n/sq.js';

const root = join(__dirname, '../../resources/js');

function vueAndJsFiles(dir) {
    return readdirSync(dir).flatMap((name) => {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) return name === 'i18n' ? [] : vueAndJsFiles(path);
        return /\.(vue|js)$/.test(name) ? [path] : [];
    });
}

const flatKeys = (dict) => Object.entries(dict).flatMap(([section, keys]) => Object.keys(keys).map((k) => `${section}.${k}`));
const lookup = (dict, key) => {
    const [section, ...rest] = key.split('.');
    return dict[section]?.[rest.join('.')];
};
const placeholders = (text) => (typeof text === 'string' ? [...text.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort() : []);

describe('translations', () => {
    it('has every key the interface uses, in English', () => {
        const missing = [];
        for (const file of vueAndJsFiles(root)) {
            const source = readFileSync(file, 'utf8');
            // Literal keys only: $t('section.key') and t('section.key', ...).
            for (const [, key] of source.matchAll(/(?:\$t|\bt)\(\s*'([a-zA-Z]+\.[a-zA-Z0-9_]+)'\s*[,)]/g)) {
                if (lookup(en, key) === undefined) missing.push(`${key} (${file.split(/[\\/]resources[\\/]js[\\/]/)[1]})`);
            }
        }
        expect([...new Set(missing)]).toEqual([]);
    });

    it('has an Albanian text for every English one', () => {
        expect(flatKeys(en).filter((key) => lookup(sq, key) === undefined)).toEqual([]);
    });

    it('keeps the same {placeholders} in both languages', () => {
        const mismatched = flatKeys(en).filter((key) => {
            const theirs = lookup(sq, key);
            return theirs !== undefined && placeholders(lookup(en, key)).join() !== placeholders(theirs).join();
        });
        expect(mismatched).toEqual([]);
    });
});
