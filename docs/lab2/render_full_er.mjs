import { readFile, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';

const directory = new URL('./diagrams/', import.meta.url);
const parts = [
  ['06-er-people', 24, 115], ['07-er-work', 1175, 115],
  ['09-er-time', 24, 1110], ['10-er-planning', 1175, 1110],
];
const sections = [];
for (const [name, x, y] of parts) {
  const svg = await readFile(new URL(name + '.svg', directory), 'utf8');
  // ER sheets use their own coordinates. They have no arrow markers or shared IDs.
  sections.push(svg.replace('<svg ', '<svg x="' + x + '" y="' + y + '" ')
    .replace(/<defs>.*?<\/defs>/s, ''));
}
const opening = '<svg xmlns="http://www.w3.org/2000/svg" width="2310" height="1880" viewBox="0 0 2310 1880">';
const header = '<title>Полная ER-модель Chronos</title><rect width="2310" height="1880" fill="white"/>' +
  '<g font-family="Arial, sans-serif" fill="#20364a"><text x="39" y="48" font-size="31" font-weight="bold">Модель данных Chronos</text>' +
  '<text x="39" y="87" font-size="22">Две черты — ровно один. Кружок и развилка — от нуля до многих. Кружок и черта — ноль или один. Карточка «ссылка» повторяет существующую сущность.</text></g>';
const output = new URL('08-er-full.svg', directory);
await writeFile(output, [opening, header, ...sections, '</svg>'].join('\n'));
console.log(fileURLToPath(output));
