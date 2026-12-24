import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

const context = vm.createContext({});
vm.runInContext(await readFile('public/static/hifi/hf-match.jsx', 'utf8'), context);
const { hfSameAuthor, hfSamePublisher, hfSameFormat } = context;

const check = (same, cases) => {
  for (const [canonical, shop, expected] of cases) {
    assert.equal(same(canonical, shop), expected, `${canonical} / ${shop}`);
  }
};

test('an author matches whatever the word order', () => check(hfSameAuthor, [
  ['Murakami, Haruki', 'Haruki Murakami', true],
  ['Lindgren, Astrid (1907–2002)', 'Astrid Lindgren', true],
  ['Nesbø, Jo', 'Jo Nesbo', true],
  ['Murakami, Haruki', 'Jūratė Nauronaitė, Haruki Murakami', true],
  ['Murakami, Haruki', 'Ryū Murakami', false],
  ['', 'Haruki Murakami', false],
  [null, 'Haruki Murakami', false],
]));

test('a publisher matches through quotes, legal form and case endings', () => check(hfSamePublisher, [
  ['Baltos lankos', 'Baltų lankų leidyba', true],
  ['„Baltų lankų“ leidyba', 'Baltos lankos', true],
  ['Obuolys [i.e. MEDIA INCOGNITO', 'Obuolys', true],
  ['Nieko rimto', 'Nieko rimto, UAB', true],
  ['Vaga', 'Leidykla VAGA', true],
  ['Baltos lankos', 'Vilniaus universiteto leidykla', false],
  ['Baltos lankos Klett', 'Baltos lankos', false],
  ['Obuolys', 'Obuoliukas', false],
  ['Leidykla', 'UAB', false],
  [null, 'Vaga', false],
]));

test('a format matches when the carrier allows the binding', () => check(hfSameFormat, [
  ['PRINTED', 'hardcover', true],
  ['ELECTRONIC', 'ebook', true],
  ['hardcover', 'hardcover', true],
  ['hardcover', 'paperback', false],
  ['PRINTED', 'ebook', false],
  ['ELECTRONIC', 'hardcover', false],
  [null, 'hardcover', false],
]));
