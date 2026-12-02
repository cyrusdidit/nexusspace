const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('assets/js/spotify-profile-song.js', 'utf8');
const events = {};
const host = {
    hidden: false,
    children: ['existing iframe'],
    replaceChildren(...children) { this.children = children; },
    append(child) { this.children.push(child); },
};
const dismiss = {
    addEventListener(name, callback) { events.dismiss = callback; },
};
const banner = {
    dataset: { trackId: '1234567890123456789012' },
    hidden: false,
    querySelector(selector) {
        if (selector === '[data-profile-song-browser-player]') return host;
        if (selector === '[data-profile-song-dismiss]') return dismiss;
        return null;
    },
};
const document = {
    body: { dataset: { spotifyProfileSongEndpoint: '/song', settingsToken: 'test-token' } },
    querySelector() { return banner; },
    querySelectorAll() { return []; },
    createElement(tagName) { return { tagName, setAttribute() {} }; },
    addEventListener() {},
};
const window = {};

vm.runInNewContext(source, {
    window,
    document,
    fetch() { throw new Error('The embed must not start playback through an account API'); },
});

assert.equal(typeof events.dismiss, 'function', 'The profile song dismiss button must be wired.');
assert.equal(host.hidden, false, 'The existing profile song embed starts visible.');
events.dismiss();
assert.equal(host.hidden, true, 'Dismissing the profile song hides its player.');
assert.deepEqual(host.children, [], 'Dismissing the profile song clears the iframe.');
assert.match(source, /open\.spotify\.com\/embed\/track\//, 'Profile songs use Spotify’s standard track embed.');
assert.match(source, /\^\[A-Za-z0-9\]\{22\}\$/, 'Only valid Spotify track IDs are embedded.');
assert.doesNotMatch(source, /sdk\.scdn\.co|Spotify\.Player|device_id|fetchPlaybackToken|onSpotifyIframeApiReady/);

console.log('Profile song iframe tests passed (7 assertions).');
