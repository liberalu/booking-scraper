-- The library describes one edition in several records, which the ISBN merges into
-- one book. The book keeps the first record's code; the others are kept here, because
-- a volume names the multi-volume work it belongs to by code.
CREATE TABLE public.book_merged_libis_codes (
    libis_code text PRIMARY KEY,
    book_id integer NOT NULL REFERENCES public.books(id) ON DELETE CASCADE
);

CREATE INDEX ix_book_merged_libis_codes_book_id ON public.book_merged_libis_codes (book_id);

-- Field 001 of the last record written to a book is that record's own code.
INSERT INTO public.book_merged_libis_codes (libis_code, book_id)
SELECT record.code, min(record.book_id)
FROM (
    SELECT book_id, btrim(substring(unimarc FROM '\n001([^\n]*)')) AS code
    FROM public.book_library_records
) AS record
JOIN public.books ON books.id = record.book_id
WHERE record.code <> '' AND books.libis_code <> record.code
GROUP BY record.code;
