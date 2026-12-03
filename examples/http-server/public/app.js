'use strict';

const answer = document.getElementById('answer');
const events = document.getElementById('events');
const stats = document.getElementById('stats');
const state = document.getElementById('state');

async function post(path, body) {
  const response = await fetch(path, { method: 'POST', headers: { 'content-type': 'application/json' }, body });
  const data = await response.json().catch(() => ({ error: `HTTP ${response.status}` }));
  return { status: response.status, data };
}

document.getElementById('job').addEventListener('submit', async (event) => {
  event.preventDefault();
  const limit = Number(document.getElementById('limit').value);
  answer.textContent = 'Counting…';
  const { status, data } = await post('/api/primes', JSON.stringify({ limit }));
  answer.textContent = status === 200
    ? `${data.primes.toLocaleString()} primes up to ${data.limit.toLocaleString()} (largest ${data.largest.toLocaleString()}), ${data.milliseconds} ms in worker ${data.pid}`
    : `Failed (${status}): ${data.error}`;
});

document.getElementById('crash').addEventListener('click', async () => {
  const { status, data } = await post('/api/crash', '');
  answer.textContent = `Crash: ${status} ${data.error ?? ''}`;
});

function showStats(s) {
  stats.replaceChildren(...Object.entries(s).flatMap(([name, value]) => {
    const dt = document.createElement('dt');
    dt.textContent = name.replace('_', ' ');
    const dd = document.createElement('dd');
    dd.textContent = String(value);
    return [dt, dd];
  }));
}

function addEvent(text) {
  const item = document.createElement('li');
  item.textContent = `${new Date().toLocaleTimeString()} ${text}`;
  events.prepend(item);
  while (events.children.length > 20) events.lastElementChild.remove();
}

function connect() {
  const feed = new WebSocket(`${location.protocol === 'https:' ? 'wss' : 'ws'}://${location.host}/feed`);
  feed.onopen = () => { state.textContent = 'open'; state.dataset.open = 'yes'; };
  feed.onclose = () => {
    state.textContent = 'closed, reconnecting';
    delete state.dataset.open;
    setTimeout(connect, 2000);
  };
  feed.onmessage = (message) => {
    const data = JSON.parse(message.data);
    if (data.type === 'hello' || data.type === 'stats') showStats(data.stats);
    if (data.type === 'job') addEvent(data.error ? `job failed: ${data.error}` : `${data.primes} primes up to ${data.limit} (worker ${data.pid})`);
  };
}
connect();
