-- silence between parts of the audio, per book (milliseconds); the old fixed values are the defaults
ALTER TABLE projects ADD COLUMN gap_paragraph_ms INTEGER NOT NULL DEFAULT 800;
ALTER TABLE projects ADD COLUMN gap_sentence_ms INTEGER NOT NULL DEFAULT 250;
ALTER TABLE projects ADD COLUMN gap_scene_ms INTEGER NOT NULL DEFAULT 1800;
