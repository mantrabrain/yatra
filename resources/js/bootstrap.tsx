/**
 * The admin app itself, loaded by main.tsx with a dynamic import.
 *
 * Kept out of the entry file on purpose: the entry (assets/admin/dist/js/app.js)
 * has a fixed name, so if page chunks imported anything from it they would do
 * so by its bare URL, while WordPress loads it as app.js?ver=…. The browser
 * then runs a second copy of the entry — from its cache after an update, i.e.
 * the previous version — which crashed pages with "… is not a function",
 * 404s on old chunk names and "removeChild" errors. With the app here, every
 * shared module lands in a content-hashed chunk and nothing imports the entry.
 */
import React from "react";
import ReactDOM from "react-dom/client";
import { QueryClient, QueryClientProvider } from "@tanstack/react-query";
import App from "./App";
import { ToastProvider } from "./components/ui/toast";
import { ErrorBoundary } from "./components/ErrorBoundary";

// Create React Query client with proper configuration
let queryClient: QueryClient;

try {
  queryClient = new QueryClient({
    defaultOptions: {
      queries: {
        refetchOnWindowFocus: false,
        retry: 1,
        staleTime: 5 * 60 * 1000, // 5 minutes
      },
    },
  });
} catch (error) {
  console.error("Error initializing QueryClient:", error);
  // Fallback: create with minimal config
  queryClient = new QueryClient();
}

// Get mount point
const rootElement = document.getElementById("yatra-app-root");

if (rootElement) {
  // Tell browser translation engines (Google Translate, Edge, etc.) not to
  // rewrite React-managed text nodes. When they do, the DOM no longer matches
  // React's fiber tree and unmounting a subtree throws
  // "Failed to execute 'removeChild' on 'Node'". Opting out here keeps
  // reconciliation safe without changing any behaviour.
  rootElement.setAttribute("translate", "no");
  rootElement.classList.add("notranslate");

  try {
    const root = ReactDOM.createRoot(rootElement);

    root.render(
      <React.StrictMode>
        <QueryClientProvider client={queryClient}>
          <ToastProvider>
            <ErrorBoundary>
              <App />
            </ErrorBoundary>
          </ToastProvider>
        </QueryClientProvider>
      </React.StrictMode>,
    );
  } catch (error) {
    console.error("Error rendering React app:", error);
    rootElement.innerHTML =
      '<div style="padding: 40px; text-align: center;"><h2>Error loading Yatra Admin</h2><p>Please refresh the page or contact support.</p></div>';
  }
}
