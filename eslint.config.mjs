import globals from "globals";
import js from "@eslint/js";
import securityPlugin from "eslint-plugin-security";

/** @type {import('eslint').Linter.Config[]} */
export default [
    // ── Global ignores ──────────────────────────────────────────────
    {
        ignores: [
            "node_modules/",
            "dist/",
            "vendor/",
            "temp/",
            "tests/",
            "demo/",
            "coverage/",
            "*.min.js",
            "bundle-analysis.json",
        ],
    },

    // ── Base: eslint recommended ────────────────────────────────────
    js.configs.recommended,

    // ── Security plugin (detect unsafe patterns) ────────────────────
    securityPlugin.configs.recommended,

    // ── Project-wide settings ───────────────────────────────────────
    {
        languageOptions: {
            ecmaVersion: 2022,
            sourceType: "script",          // most files are plain scripts, not ESM
            globals: {
                ...globals.browser,
                bootstrap: "readonly",      // Bootstrap 5 global
                TCPDF: "readonly",
                Chart: "readonly",
                flatpickr: "readonly",
                Sortable: "readonly",
                tinymce: "readonly",        // TinyMCE rich text editor
                HOAInsights: "readonly",    // AI insights module
                App: "readonly",            // App singleton (used in inline handlers)
            },
        },

        rules: {
            // ── Errors & correctness ────────────────────────────────
            "no-undef": "warn",                       // catch typos; warn not error (large legacy)
            "no-unused-vars": ["warn", {
                "argsIgnorePattern": "^_",
                "varsIgnorePattern": "^_",
            }],
            "no-redeclare": "error",
            "no-dupe-keys": "error",
            "no-duplicate-case": "error",
            "no-self-assign": "error",
            "no-self-compare": "error",
            "no-constant-binary-expression": "error",
            "no-template-curly-in-string": "warn",

            // ── Security hardening ──────────────────────────────────
            "no-eval": "error",
            "no-implied-eval": "error",
            "no-new-func": "error",
            "no-script-url": "error",
            "no-proto": "error",

            // ── Best practices ──────────────────────────────────────
            "eqeqeq": ["warn", "smart"],              // prefer === but allow == null
            "no-var": "warn",                          // prefer let/const
            "prefer-const": ["warn", { "destructuring": "all" }],
            "no-throw-literal": "error",
            "no-return-assign": "error",
            "no-sequences": "error",
            "no-lonely-if": "warn",
            "no-unneeded-ternary": "warn",
            "object-shorthand": ["warn", "properties"],
            "prefer-template": "off",                  // large codebase uses concatenation

            // ── Security plugin tuning ──────────────────────────────
            "security/detect-object-injection": "off", // too many false positives in vanilla JS
            "security/detect-non-literal-regexp": "off",
        },
    },

    // ── Override for ES module files (esbuild entry points) ─────────
    {
        files: ["app/js/**/*.js", "saas/js/**/*.js", "admin/js/**/*.js"],
        languageOptions: {
            sourceType: "module",
        },
    },
];
