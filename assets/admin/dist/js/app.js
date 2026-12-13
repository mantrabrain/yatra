const __vite__mapDeps=(i,m=__vite__mapDeps,d=(m.f||(m.f=["../../../dist/js/bootstrap-D_30XGzy.js","../../../dist/js/react-vendor-C9awksku.js","../css/react-vendor.css","../../../dist/js/vite-runtime-CQrtv1eE.js","../../../dist/js/ErrorBoundary-CTE329aC.js"])))=>i.map(i=>d[i]);
import { _ as __vitePreload } from "../../../dist/js/vite-runtime-CQrtv1eE.js";
/* empty css                              */
window.addEventListener("vite:preloadError", () => {
  const KEY = "yatra-last-chunk-reload";
  const last = Number(window.sessionStorage.getItem(KEY) || 0);
  const now = Date.now();
  if (now - last > 1e4) {
    window.sessionStorage.setItem(KEY, String(now));
    window.location.reload();
  }
});
__vitePreload(() => import("../../../dist/js/bootstrap-D_30XGzy.js").then((n) => n.aL), true ? __vite__mapDeps([0,1,2,3,4]) : void 0, import.meta.url);
//# sourceMappingURL=app.js.map
