globalThis.formatResearchAbstractQrPayload = function (title, abstract) {
  const cleanAbstract = String(abstract || '').replace(/\r\n?|\n/g, '\n').trim();
  if (!cleanAbstract) throw new Error('There is no abstract text to encode.');

  return cleanAbstract;
};
