const scriptPath = require('node:path').resolve(process.argv[1] || '').replaceAll('\\', '/');

if (
  process.env.PEST_BROWSER_SERVER_KEEPALIVE !== '0' &&
  /\/node_modules\/playwright\/cli\.js$/i.test(scriptPath) &&
  process.argv.includes('run-server')
) {
  for (const method of ['on', 'once', 'addListener', 'prependListener', 'prependOnceListener']) {
    const original = process.stdin[method];

    process.stdin[method] = function (eventName, listener, ...args) {
      if (eventName === 'close') return this;
      return original.call(this, eventName, listener, ...args);
    };
  }
}
