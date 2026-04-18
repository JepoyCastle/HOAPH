/**
 * Global type declarations for third-party libraries loaded via CDN.
 */

/** Bootstrap 5 — loaded via CDN in HTML pages */
declare namespace bootstrap {
    class Toast {
        constructor(element: Element, options?: { delay?: number; autohide?: boolean; animation?: boolean });
        show(): void;
        hide(): void;
        dispose(): void;
        static getInstance(element: Element): Toast | null;
    }

    class Modal {
        constructor(element: Element | null, options?: Record<string, unknown>);
        show(): void;
        hide(): void;
        toggle(): void;
        dispose(): void;
        static getInstance(element: Element | null): Modal | null;
        static getOrCreateInstance(element: Element | null): Modal;
    }

    class Collapse {
        constructor(element: Element, options?: Record<string, unknown>);
        show(): void;
        hide(): void;
        toggle(): void;
        dispose(): void;
        static getInstance(element: Element): Collapse | null;
    }

    class Tooltip {
        constructor(element: Element, options?: Record<string, unknown>);
        show(): void;
        hide(): void;
        dispose(): void;
        static getInstance(element: Element): Tooltip | null;
    }

    class Popover {
        constructor(element: Element, options?: Record<string, unknown>);
        show(): void;
        hide(): void;
        dispose(): void;
        static getInstance(element: Element): Popover | null;
    }

    class Dropdown {
        constructor(element: Element, options?: Record<string, unknown>);
        show(): void;
        hide(): void;
        toggle(): void;
        dispose(): void;
        static getInstance(element: Element): Dropdown | null;
    }

    class Tab {
        constructor(element: Element);
        show(): void;
        dispose(): void;
        static getInstance(element: Element): Tab | null;
    }

    class Offcanvas {
        constructor(element: Element, options?: Record<string, unknown>);
        show(): void;
        hide(): void;
        toggle(): void;
        dispose(): void;
        static getInstance(element: Element): Offcanvas | null;
    }
}

/** SheetJS (XLSX) — loaded via CDN */
declare const XLSX: {
    utils: {
        book_new(): unknown;
        aoa_to_sheet(data: unknown[][]): Record<string, { v?: unknown; z?: string; [k: string]: unknown }> & { '!cols'?: { wch: number }[] };
        book_append_sheet(wb: unknown, ws: unknown, name: string): void;
        encode_cell(cell: { r: number; c: number }): string;
    };
    writeFile(wb: unknown, filename: string): void;
};
