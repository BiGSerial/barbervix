-- Banco separado para a suíte de testes.
CREATE DATABASE barbervix_test OWNER barbervix;
\c barbervix
CREATE EXTENSION IF NOT EXISTS btree_gist;
\c barbervix_test
CREATE EXTENSION IF NOT EXISTS btree_gist;
