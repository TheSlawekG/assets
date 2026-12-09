# AGENTS.md

## Purpose

This repository contains an internal Guala Closures application.

All changes must comply with the requirements defined in:

* BRAND.md
* DESIGN.md
* SECURITY.md
* PRODUCT.md

## Technology Standards

### Default for new substantial applications

Use this stack for dashboards, workflow tools, live operational views, complex forms, role-aware interfaces, or applications expected to grow:

* PHP 8.5+ for server-side APIs and business logic
* MySQL 8.4+ for persistent data
* React 19
* TypeScript
* Vite
* Tailwind CSS
* TanStack Query for browser API state
* Zod for client-side validation of API responses
* React Hook Form for non-trivial forms
* Keycloak/OIDC for human authentication and role-based access

Keep browser code separate from PHP API code. The browser must never connect directly to MySQL.

### Simple applications

Use server-rendered PHP with HTML5, CSS3, and limited JavaScript when the application is a small form, report, static information page, or simple internal utility.

Do not introduce React solely because it is the default stack. Choose the smallest stack that safely meets the application's needs.

### Existing applications

Do not rewrite stable PHP applications solely to adopt React. Modernise incrementally when a real product, usability, security, or maintainability need justifies it.

### Dependencies and UI

Avoid unnecessary dependencies. Do not mix Bootstrap and Tailwind in a new application. Follow the project's `BRAND.md` and `DESIGN.md`; reuse approved components and visual patterns where they exist.

## Development Principles

* Reliability is more important than visual effects.
* Simplicity is preferred over complexity.
* Existing functionality must not be broken.
* Maintain backwards compatibility whenever possible.
* Minimise database schema changes.

## User Environment

Applications may be used on:

* Desktop PCs
* Factory-floor tablets
* Reception tablets
* Wall-mounted displays
* TV dashboards

Interfaces must remain usable on all supported devices.

## Coding Standards

* Use prepared SQL statements.
* Validate all user input.
* Escape all output.
* Avoid duplicate code.
* Keep functions small and maintainable.
* Use meaningful variable names.

## Before Completing Work

Always:

* Check for PHP errors.
* Check browser console errors.
* Verify responsive layouts.
* Verify database queries.
* Verify authentication still works.
* Verify role-based permissions.

## Shared Server Access

Before any server access, deployment, database migration, reverse-proxy change, or other cross-application work, read `ENGINEERING_SERVER_ACCESS.md` in this directory. Repository-specific `AGENTS.md` instructions override this shared guide where they are more restrictive.

## UI Consistency

Do not invent new colour schemes.

Always follow BRAND.md and DESIGN.md.
