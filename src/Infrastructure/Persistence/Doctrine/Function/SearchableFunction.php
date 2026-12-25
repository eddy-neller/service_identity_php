<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Function;

use Doctrine\ORM\Query\AST\Functions\FunctionNode;
use Doctrine\ORM\Query\AST\Node;
use Doctrine\ORM\Query\Parser;
use Doctrine\ORM\Query\SqlWalker;
use Doctrine\ORM\Query\TokenType;

/**
 * `SEARCHABLE(texte)` : le texte sans accents ni majuscules, à appliquer des deux côtés d'un `LIKE`.
 * `normalize()` sépare chaque lettre de ses accents, que l'expression retire : PostgreSQL le fait
 * sans l'extension `unaccent`.
 */
final class SearchableFunction extends FunctionNode
{
    private Node $text;

    public function getSql(SqlWalker $sqlWalker): string
    {
        return sprintf(
            "LOWER(REGEXP_REPLACE(NORMALIZE(%s, NFD), '[\\u0300-\\u036f]', '', 'g'))",
            $sqlWalker->walkStringPrimary($this->text),
        );
    }

    public function parse(Parser $parser): void
    {
        $parser->match(TokenType::T_IDENTIFIER);
        $parser->match(TokenType::T_OPEN_PARENTHESIS);

        $this->text = $parser->StringPrimary();

        $parser->match(TokenType::T_CLOSE_PARENTHESIS);
    }
}
