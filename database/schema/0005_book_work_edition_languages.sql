-- work_code is LIBIS's id of the work this book is one edition of, so editions
-- with different ISBNs (print, audio, translation) can be grouped.
ALTER TABLE public.books
    ADD COLUMN languages text[],
    ADD COLUMN edition text,
    ADD COLUMN work_code text,
    ADD COLUMN work_title text;
