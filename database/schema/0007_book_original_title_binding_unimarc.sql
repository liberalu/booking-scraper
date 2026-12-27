ALTER TABLE public.books
    ADD COLUMN original_title text,
    ADD COLUMN binding text;

-- The library's whole record, so a field nobody read yet does not take another
-- scan of every book. Kept apart: at 3 kB each it would slow every pass over books.
CREATE TABLE public.book_library_records (
    book_id integer PRIMARY KEY REFERENCES public.books(id) ON DELETE CASCADE,
    unimarc text NOT NULL,
    updated_at timestamp with time zone DEFAULT now() NOT NULL
);
