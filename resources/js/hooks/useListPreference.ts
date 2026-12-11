/**
 * Remember a list screen's sort and filters between visits.
 *
 * Each admin list (Bookings, Payments, …) keeps its own entry in one
 * localStorage object, so leaving a list and coming back shows it the way the
 * operator left it. Per browser, per site (localStorage is per origin).
 *
 * A stored value is used only if it is still valid: the same type as the
 * default and, when `allowed` is given, one of those values — so a status or
 * sort column removed in a later version falls back to the default instead of
 * leaving the list empty.
 *
 * @package Yatra
 */

import { useCallback, useState } from "react";

const STORAGE_KEY = "yatra-list-preferences";

type Store = Record<string, Record<string, unknown>>;

function readStore(): Store {
  if (typeof window === "undefined" || !window.localStorage) {
    return {};
  }
  try {
    const parsed = JSON.parse(window.localStorage.getItem(STORAGE_KEY) || "{}");
    return parsed && typeof parsed === "object" && !Array.isArray(parsed)
      ? (parsed as Store)
      : {};
  } catch (e) {
    return {};
  }
}

function writeValue(list: string, key: string, value: unknown): void {
  if (typeof window === "undefined" || !window.localStorage) {
    return;
  }
  try {
    const store = readStore();
    const entry =
      store[list] && typeof store[list] === "object" ? store[list] : {};
    entry[key] = value;
    store[list] = entry;
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify(store));
  } catch (e) {
    // Storage full or disabled (private mode): the list still works, it just
    // won't be remembered.
  }
}

export function readListPreference<T extends string | number | boolean>(
  list: string,
  key: string,
  initial: T,
  allowed?: readonly T[],
): T {
  const stored = readStore()[list]?.[key];
  if (stored === undefined || typeof stored !== typeof initial) {
    return initial;
  }
  if (allowed && !allowed.includes(stored as T)) {
    return initial;
  }
  return stored as T;
}

/**
 * useState that is saved per list.
 *
 * @param list    List id, e.g. "bookings".
 * @param key     Setting within the list, e.g. "sortBy".
 * @param initial Default (also decides the accepted type).
 * @param allowed Optional whitelist of accepted values.
 */
export function useListPreference<T extends string | number | boolean>(
  list: string,
  key: string,
  initial: T,
  allowed?: readonly T[],
): [T, (value: T) => void] {
  const [value, setValue] = useState<T>(() =>
    readListPreference(list, key, initial, allowed),
  );

  const update = useCallback(
    (next: T) => {
      setValue(next);
      writeValue(list, key, next);
    },
    [list, key],
  );

  return [value, update];
}
