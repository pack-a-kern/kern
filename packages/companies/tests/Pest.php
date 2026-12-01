<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Kern\Companies\Tests\TestCase;

/*
 * `Feature/` boots Laravel over the package's migrations; `Unit/` is plain PHP over plain classes.
 */
uses(TestCase::class, RefreshDatabase::class)->in('Feature');

/** A `CautareDosare` SOAP answer with two cases, shared by the parser and the fetch tests. */
function portalXml(): string
{
    return <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xmlns:xsd="http://www.w3.org/2001/XMLSchema">
  <soap:Body>
    <CautareDosareResponse xmlns="portalquery.just.ro">
      <CautareDosareResult>
        <Dosar>
          <parti>
            <DosarParte><nume>POPESCU ION</nume><calitateParte>Creditor</calitateParte></DosarParte>
            <DosarParte><nume>EXEMPLU HERĂSTRĂU S.R.L.</nume><calitateParte>Debitor</calitateParte></DosarParte>
          </parti>
          <numar>4443/3/2024</numar>
          <data>2024-02-12T00:00:00+02:00</data>
          <institutie>TribunalulBUCURESTI</institutie>
          <obiect>procedura insolventei</obiect>
          <stadiuProcesualNume>Fond</stadiuProcesualNume>
          <categorieCazNume>Faliment</categorieCazNume>
          <dataModificare>2024-03-01T10:00:00+02:00</dataModificare>
        </Dosar>
        <Dosar>
          <parti>
            <DosarParte><nume>SOCIETATEA EXEMPLU HERASTRAU SRL</nume><calitateParte>Parat</calitateParte></DosarParte>
          </parti>
          <numar>17637/299/2024</numar>
          <data>2024-06-11T00:00:00+03:00</data>
          <institutie>JudecatoriaSECTORUL1BUCURESTI</institutie>
          <obiect>cerere de valoare redusa</obiect>
          <stadiuProcesualNume>Fond</stadiuProcesualNume>
          <dataModificare>2024-06-15T09:00:00+03:00</dataModificare>
        </Dosar>
      </CautareDosareResult>
    </CautareDosareResponse>
  </soap:Body>
</soap:Envelope>
XML;
}
