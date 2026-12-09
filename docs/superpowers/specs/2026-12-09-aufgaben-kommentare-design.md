# Kommentare an Aufgaben – Design

Stand: 2026-12-09 · Größe: kleine Erweiterung

## Warum

Zu einer Aufgabe sollen Kommentare möglich sein – als Notiz für sich selbst oder zur
Abstimmung mit einer anderen Person bzw. dem Agenten (eigenes Konto, arbeitet über die API).

## Ziele

- Kommentare im Detail-Modal einer Aufgabe lesen, schreiben, eigene löschen.
- Dieselben Funktionen über die API (App und Agent).
- Push an die anderen Beteiligten, sobald ein Kommentar eingeht.

## Nicht-Ziele

- Kommentare bearbeiten, Markdown/Formatierung, Anhänge, Erwähnungen (@).
- Kommentarzähler in der Aufgabenliste (bewusst weggelassen, später nachrüstbar).
- Kommentare an Listen oder Listeneinträgen.
- Einschränkung der Agentenrechte (siehe Entscheidung: Agent behält Vollrechte).

## Ansätze

| Ansatz | Bewertung |
|---|---|
| **Eigene Tabelle `task_comments`** | gewählt – Autor/Zeit je Kommentar, Push pro Kommentar, sauber per API |
| An die Beschreibung anhängen | verworfen – kein Autor, keine Benachrichtigung, Agent überschreibt leicht |
| Polymorphe Kommentare | verworfen – Vorrat für nicht verlangte Anwendungsfälle |

## Design

**Daten** – Migration `create_task_comments_table`:
`id`, `task_id` (FK, `cascadeOnDelete`), `user_id` (nullable FK, `nullOnDelete`),
`body` (text), `timestamps`, Index `(task_id, created_at)`.
Ein gelöschtes Konto lässt seine Kommentare stehen; angezeigt als „Ehemaliges Konto“.

**Model** – `TaskComment` (belongsTo `task`, `author` → User); `Task::comments()` hasMany,
explizit sortiert nach `created_at`, `id` aufsteigend (ältester zuerst, wie ein Verlauf).

**Rechte** – `TaskCommentPolicy`:
- ansehen/schreiben: wer die Aufgabe sehen darf (`TaskPolicy::view` – Eigentümer, aktuell Zuständige).
- löschen: nur der Autor.

**Validierung** – `body` required, string, getrimmt, max. 2000 Zeichen. Reiner Text,
Ausgabe escaped mit `whitespace-pre-line`.

**Weboberfläche** – eigene Livewire-Komponente `TaskComments` (Prop: Task-ID), eingebettet
ins Detail-Modal unter den Feldern mit `wire:key` je Aufgabe. Liste (Autor, relative Zeit
mit Datum im Tooltip, Text, Löschen-Button bei eigenen), darunter Textarea + „Kommentieren“.
Eigene Komponente statt Logik im schon großen `TaskManager`.

**API** (Sanctum, wie bestehende Task-Routen):
- `GET /api/tasks/{task}/comments` → Liste, gleiche Sortierung
- `POST /api/tasks/{task}/comments` → `201` mit Kommentar
- `DELETE /api/tasks/{task}/comments/{comment}` → `204` (Comment muss zur Task gehören)
JSON: `id`, `task_id`, `body`, `author: {id, name} | null`, `created_at`, `updated_at`.

**Benachrichtigung** – `TaskCommentedNotification` nach Vorbild `TaskAssignedNotification`:
`ShouldQueue`, FCM, nur bei `notify_push` und vorhandenem Gerät. Empfänger: Eigentümer und
aktuell Zuständige, ohne den Autor, ohne Dubletten. Titel „Neuer Kommentar: {Titel}“ (de/en
nach `language`), Body „{Name}: {Text, gekürzt auf 100 Zeichen}“, Daten
`{task_id, comment_id, type: 'commented'}`. Ausgelöst beim Anlegen des Kommentars (Observer
oder Action, eine Stelle für Web und API).

**Übersetzungen** – neue Strings in `lang/de.json`. Hinweis: Der parallele Branch
`feat/uebersetzung-de-en` ändert die Sprachdateien; beim Zusammenführen ggf. Konflikte
in `lang/*.json`.

**Tests** – Feature-Tests für Policy, API (inkl. fremde Aufgabe → 403, Comment einer anderen
Task → 404), Livewire-Komponente und Empfängerauswahl der Notification (`Notification::fake`).

## Dem Umsetzenden überlassen

Observer vs. kleine Action-Klasse für das Anlegen + Benachrichtigen; genaues Markup/Styling
im Stil des bestehenden Modals.
