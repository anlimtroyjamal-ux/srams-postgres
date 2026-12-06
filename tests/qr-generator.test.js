const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const vm = require('node:vm');
const jsQR = require('jsqr');

const context = {};
vm.runInNewContext(fs.readFileSync('assets/qrcode-generator.js', 'utf8'), context);
vm.runInNewContext(fs.readFileSync('assets/qrcode-generator-utf8.js', 'utf8'), context);
vm.runInNewContext(fs.readFileSync('assets/qr-payload.js', 'utf8'), context);

function decodeQr(qr, scale = 5, margin = 4) {
  const modules = qr.getModuleCount();
  const size = (modules + margin * 2) * scale;
  const pixels = new Uint8ClampedArray(size * size * 4);
  pixels.fill(255);
  for (let row = 0; row < modules; row++) {
    for (let col = 0; col < modules; col++) {
      if (!qr.isDark(row, col)) continue;
      for (let y = margin * scale + row * scale; y < margin * scale + (row + 1) * scale; y++) {
        for (let x = margin * scale + col * scale; x < margin * scale + (col + 1) * scale; x++) {
          const offset = (y * size + x) * 4;
          pixels[offset] = pixels[offset + 1] = pixels[offset + 2] = 0;
        }
      }
    }
  }
  return jsQR(pixels, size, size, { inversionAttempts: 'dontInvert' });
}

test('generates a QR matrix containing UTF-8 text', () => {
  const abstract = 'Abstract text with UTF-8: café\nSecond line; comma, slash \\';
  const text = context.formatResearchAbstractQrPayload('Research title', abstract);
  const qr = context.qrcode(0, 'L');
  qr.addData(text, 'Byte');
  qr.make();

  assert.deepEqual(Array.from(context.qrcode.stringToBytes(text)), Array.from(Buffer.from(text, 'utf8')));
  assert.match(qr.createSvgTag({ cellSize: 2, margin: 4 }), /^<svg/);
  assert.equal(decodeQr(qr).data, text);
  assert.equal(text, `Research title\n\n${abstract}`);
  assert.doesNotMatch(text, /^(BEGIN:VNOTE|https?:\/\/|www\.)/i);
});

test('supports the maximum single-QR UTF-8 payload', () => {
  const qr = context.qrcode(0, 'L');
  const maxPayload = 'A'.repeat(2946);
  const text = context.formatResearchAbstractQrPayload('Title', maxPayload);
  assert.equal(Buffer.byteLength(text, 'utf8'), 2953);
  qr.addData(text, 'Byte');
  qr.make();

  assert.equal(qr.getModuleCount(), 177);
  assert.equal(decodeQr(qr, 3).data, text);
});

test('rejects payloads larger than one QR code can hold', () => {
  const qr = context.qrcode(0, 'L');
  qr.addData('A'.repeat(2954), 'Byte');
  assert.throws(() => qr.make());
});
