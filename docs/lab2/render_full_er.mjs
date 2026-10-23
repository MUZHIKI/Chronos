// Graphviz is a build-time tool only. Install @viz-js/viz in a temporary folder.
import {readFile,writeFile} from 'node:fs/promises';
import {pathToFileURL,fileURLToPath} from 'node:url';
import {dirname,join} from 'node:path';
const root=dirname(fileURLToPath(import.meta.url));
const modulePath=process.argv[2]||'/private/tmp/chronos-diagram-tools/node_modules/@viz-js/viz/dist/viz.js';
const {instance}=await import(pathToFileURL(modulePath).href);
const viz=await instance();
const dot=await readFile(join(root,'diagrams/08-er-full.dot'),'utf8');
await writeFile(join(root,'diagrams/08-er-full.svg'),viz.renderString(dot,{format:'svg'}));
console.log('Full ER diagram rendered');
