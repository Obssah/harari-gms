// Trace each colour mask of the emblem and write one SVG.
// usage: node trace.js <layers dir> <out.svg> <dir with node_modules> <tolerance> <grid>
const path = require('path');
const fs = require('fs');
const potrace = require(path.join(process.argv[4], 'node_modules', 'potrace'));
const dir = process.argv[2], out = process.argv[3];
const TOL = parseFloat(process.argv[5] || '1');
const UNIT = parseInt(process.argv[6] || '1280', 10);
const SIZE = 2560;
const COLOURS = { sky: '#6CCEF5', green: '#4DB950', yellow: '#EFE622', red: '#EA212B', white: '#FFF', black: '#151515' };

function trace(file) {
  return new Promise((resolve, reject) => {
    const t = new potrace.Potrace({ turdSize: 600, optCurve: true, optTolerance: TOL, alphaMax: 1, threshold: 128 });
    t.loadImage(file, err => err ? reject(err) : resolve(t.getPathTag()));
  });
}

// Absolute M/L/C commands at the traced size become relative whole numbers on the grid.
function shrink(d) {
  const tokens = d.match(/[MLCZz]|-?\d+(?:\.\d+)?/g);
  let i = 0, x = 0, y = 0, sx = 0, sy = 0, res = '', last = '';
  const num = () => Math.round(parseFloat(tokens[i++]) * UNIT / SIZE);
  const put = (cmd, vals) => {
    let part = (cmd === last && cmd !== 'm') ? '' : cmd;
    for (const v of vals) {
      const s = String(v);
      part += (part === '' || /[a-zA-Z]$/.test(part) || s[0] === '-') && !(part === '' && s[0] !== '-') ? s : ' ' + s;
    }
    if (part[0] !== '-' && !/^[a-zA-Z]/.test(part)) part = ' ' + part;
    res += part; last = cmd;
  };
  let cmd = '';
  while (i < tokens.length) {
    if (/[MLCZz]/.test(tokens[i])) { cmd = tokens[i++]; if (cmd === 'Z' || cmd === 'z') { res += 'z'; last = 'z'; x = sx; y = sy; continue; } }
    if (cmd === 'M') { const nx = num(), ny = num(); put('m', [nx - x, ny - y]); x = sx = nx; y = sy = ny; cmd = 'L'; }
    else if (cmd === 'L') { const nx = num(), ny = num(); if (nx !== x || ny !== y) put('l', [nx - x, ny - y]); x = nx; y = ny; }
    else if (cmd === 'C') { const a = num(), b = num(), c = num(), e = num(), nx = num(), ny = num(); put('c', [a - x, b - y, c - x, e - y, nx - x, ny - y]); x = nx; y = ny; }
    else throw new Error('unexpected ' + cmd);
  }
  return res;
}

(async () => {
  let body = '';
  for (const [name, fill] of Object.entries(COLOURS)) {
    const tag = await trace(path.join(dir, name + '.png'));
    body += `<path fill="${fill}" fill-rule="evenodd" d="${shrink(/\sd="([^"]+)"/.exec(tag)[1])}"/>`;
  }
  fs.writeFileSync(out, `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${UNIT} ${UNIT}">${body}</svg>\n`);
  console.log(out, fs.statSync(out).size);
})();
