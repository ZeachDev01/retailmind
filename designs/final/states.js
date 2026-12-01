const requestedState = new URLSearchParams(window.location.search).get('state');
const pendingCounts = new Map([
  ['short', 2], ['long', 4], ['empty', 0], ['loading', null],
  ['error', null], ['staff', 1], ['unavailable', 2],
]);
const state = pendingCounts.has(requestedState) ? requestedState : 'short';
const pendingCount = pendingCounts.get(state);
document.body.dataset.state = state;

for (const element of document.querySelectorAll('[data-show]')) {
  element.hidden = !element.dataset.show.split(' ').includes(state);
}
for (const badge of document.querySelectorAll('[data-pending-count]')) {
  badge.hidden = pendingCount === null;
  badge.textContent = pendingCount;
  if (badge.hasAttribute('aria-label')) badge.setAttribute('aria-label', pendingCount + ' pending');
}
const bell = document.querySelector('.bell');
bell.setAttribute('aria-label', pendingCount === null ? 'Notifications' : 'Notifications, ' + pendingCount + ' pending');
document.querySelector('[data-due-count]').textContent = state === 'long' ? '3' : '1';
