import "./css/index.css";

// When a lazily-loaded page chunk fails to load — almost always because a new
// build replaced the content-hashed chunk while this tab still holds an old
// reference — Vite fires `vite:preloadError`. Reload once to fetch the current
// bundle instead of crashing with "Failed to fetch dynamically imported module".
// The time-based guard prevents a reload loop if the chunk is genuinely missing.
window.addEventListener("vite:preloadError", () => {
  const KEY = "yatra-last-chunk-reload";
  const last = Number(window.sessionStorage.getItem(KEY) || 0);
  const now = Date.now();
  if (now - last > 10000) {
    window.sessionStorage.setItem(KEY, String(now));
    window.location.reload();
  }
});

// The app lives in bootstrap.tsx (see there why it is not in this entry file).
import("./bootstrap");
