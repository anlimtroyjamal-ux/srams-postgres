const fs = require('node:fs');
const path = require('node:path');

const packageDist = path.dirname(require.resolve('qrcode-generator'));
const assetsDir = path.join(__dirname, '..', 'assets');
fs.copyFileSync(path.join(packageDist, 'qrcode.js'), path.join(assetsDir, 'qrcode-generator.js'));
fs.copyFileSync(path.join(packageDist, 'qrcode_UTF8.js'), path.join(assetsDir, 'qrcode-generator-utf8.js'));
