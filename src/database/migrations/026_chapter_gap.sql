-- silence at the end of each chapter (and of the spoken title), before the next one starts (milliseconds)
ALTER TABLE projects ADD COLUMN gap_chapter_ms INTEGER NOT NULL DEFAULT 2000;
