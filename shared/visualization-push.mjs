// One resource-scoped stream shared by waveform/spectrogram panels. The short
// lived subscriber token is held in memory, never in a URL or persistent store.
const streams = new Map();

function subscribe(descriptor, listener) {
  if (globalThis.location && new URL(descriptor.url, location.href).origin !== location.origin) {
    throw new Error('The visualization stream must use the site origin.');
  }
  let stream = streams.get(descriptor.url);
  if (!stream) {
    stream = {descriptor, listeners: new Set(), abort: new AbortController(), opened: false};
    streams.set(descriptor.url, stream);
  }
  stream.descriptor = descriptor;
  stream.listeners.add(listener);
  const emit = event => {
    for (const callback of [...stream.listeners]) callback(event);
  };
  if (!stream.running) {
    stream.running = true;
    (async () => {
      let retry = 500;
      while (!stream.abort.signal.aborted) {
        let response;
        try {
          response = await fetch(stream.descriptor.url, {
            credentials: 'same-origin', signal: stream.abort.signal, cache: 'no-store',
            headers: {Authorization: 'Bearer ' + stream.descriptor.token, Accept: 'text/event-stream'},
          });
          if (!response.ok || !response.body) throw new Error('Visualization stream unavailable.');
          stream.opened = true;
          retry = 500;
          // Snapshot AFTER opening: completion between the initial HTTP status
          // request and subscription cannot strand a waiting panel.
          emit({kind: 'open'});
          const reader = response.body.getReader();
          const decoder = new TextDecoder();
          let buffer = '';
          try {
            while (!stream.abort.signal.aborted) {
              const chunk = await reader.read();
              if (chunk.done) break;
              buffer = (buffer + decoder.decode(chunk.value, {stream: true})).replace(/\r\n/g, '\n');
              let end;
              while ((end = buffer.indexOf('\n\n')) !== -1) {
                const frame = buffer.slice(0, end);
                buffer = buffer.slice(end + 2);
                const data = frame.split('\n').filter(line => line.startsWith('data:'))
                  .map(line => line.slice(5).replace(/^ /, '')).join('\n');
                if (!data) continue; // SSE heartbeats are comments.
                try { emit({kind: 'event', event: JSON.parse(data)}); }
                catch (error) { /* Ignore malformed frames; reconnect snapshots recover state. */ }
              }
              if (buffer.length > 1048576) throw new Error('Invalid visualization event stream.');
            }
          }
          finally { reader.releaseLock(); }
        }
        catch (error) {
          if (stream.abort.signal.aborted) break;
        }
        finally {
          stream.opened = false;
          if (response?.body) await response.body.cancel().catch(() => {});
        }
        if (stream.abort.signal.aborted) break;
        // Also recheck access/obtain a fresh scoped token after connection loss.
        emit({kind: 'reconnect'});
        await new Promise(resolve => {
          const done = () => { clearTimeout(timer); stream.abort.signal.removeEventListener('abort', done); resolve(); };
          const timer = setTimeout(done, retry);
          stream.abort.signal.addEventListener('abort', done, {once: true});
          if (stream.abort.signal.aborted) done();
        });
        retry = Math.min(retry * 2, 30000);
      }
    })().catch(() => emit({kind: 'reconnect'}));
  }
  else if (stream.opened) queueMicrotask(() => listener({kind: 'open'}));

  return {
    update: value => { stream.descriptor = value; },
    close() {
      stream.listeners.delete(listener);
      if (!stream.listeners.size) {
        stream.abort.abort();
        streams.delete(descriptor.url);
      }
    },
  };
}

export function waitForVisualizationPush(url, descriptor, signal, timeout) {
  return new Promise((resolve, reject) => {
    let subscription;
    let checking = false;
    let checkAgain = false;
    let done = false;
    const finish = (error, data) => {
      if (done) return;
      done = true;
      clearTimeout(timer);
      signal.removeEventListener('abort', abort);
      subscription?.close();
      if (error) reject(error); else resolve(data);
    };
    const abort = () => finish(new DOMException('Aborted', 'AbortError'));
    const timer = setTimeout(() => finish(new Error('Still preparing the visualization. Please retry shortly.')), timeout);
    signal.addEventListener('abort', abort, {once: true});
    if (signal.aborted) { abort(); return; }
    const snapshot = async () => {
      if (done) return;
      if (checking) { checkAgain = true; return; }
      checking = true;
      try {
        const response = await fetch(url, {signal, credentials: 'same-origin', cache: 'no-store'});
        if (response.status === 401 || response.status === 403) throw new Error('Access denied. Please reload the viewer.');
        const data = await response.json();
        if (response.status === 200 && data.status === 'ready') finish(null, data);
        else if (response.status !== 202 || data.status !== 'pending') {
          finish(new Error(data.message || 'Visualization unavailable. Please retry.'));
        }
        else if (data.push) subscription.update(data.push);
      }
      catch (error) { finish(error); }
      finally {
        checking = false;
        if (checkAgain && !done) { checkAgain = false; snapshot(); }
      }
    };
    try {
      subscription = subscribe(descriptor, event => {
        if (event.kind !== 'event') { snapshot(); return; }
        const payload = event.event.payload || {};
        const view = new URL(url, 'https://local.invalid').searchParams.get('view') || 'spectrogram';
        if (event.event.type === 'visualization.status'
          && 'visualization:' + payload.key === descriptor.resource
          && (payload.view === view || payload.view === 'all'
            || (view === 'waveform' && payload.view === 'spectrogram' && payload.status === 'ready'))) snapshot();
      });
    }
    catch (error) { finish(error); }
  });
}
