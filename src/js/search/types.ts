/**
 * @file
 * Shared types for the neo_search frontend.
 */

export interface NeoSearchEnvelope {
  query: string;
  variation: string;
  total: number;
  empty: boolean;
  emptyMessage: string | null;
  /**
   * Set only on the popular searches state (the exact empty query): the
   * number of popular search chips in the html.
   */
  popular?: number;
  /** Set only when the variation shows counts: the results in the panel. */
  shown?: number;
  /**
   * The panel body, rendered server-side by the search_quick component.
   *
   * Injected verbatim; the per-result data is deliberately not on the wire.
   * Every selectable row within carries role="option" and an href — that is the
   * whole contract between the component and this code.
   */
  html: string;
}

/**
 * Panel behavior only.
 *
 * Anything that shapes the results markup — the column count, the all-results
 * label — is a prop on the server-rendered search_quick component and is
 * deliberately absent here.
 */
export interface NeoSearchConfig {
  id: string;
  endpoint: string;
  selectors: string[];
  display: 'list' | 'cards';
  panelAnchor: string;
  /**
   * List display: 'end' right-aligns the panel to the input's wrapper (the
   * surround wrapper selector, else the closest form) instead of hanging it
   * from the input's left edge. Ignored while surrounding.
   */
  panelAlign: 'start' | 'end';
  /**
   * List display: align the panel to a wrapper around the input.
   *
   * The panel matches the wrapper's box instead of the bare input's, and the
   * wrapper carries `is-neo-search-open` while the panel shows, so a theme can
   * style it as a collar. The panel stays body-appended either way.
   */
  surround: boolean;
  /** Ancestor selector for the surround wrapper; '' means the closest form. */
  surroundAnchor: string;
  /** Published to the wrapper as --neo-search-overhang, for the theme's use. */
  surroundOverhang: number;
  minChars: number;
  maxChars: number;
  debounce: number;
  breakpoint: string;
  /**
   * Whether the variation has popular searches. When it does, focusing the
   * input while it is empty fetches and shows them (the exact empty query).
   */
  popular: boolean;
}
