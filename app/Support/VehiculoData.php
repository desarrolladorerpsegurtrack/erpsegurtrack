<?php
namespace App\Support;

class VehiculoData
{
    // Class implementation
    public static function getBrands(): array
    {
        return [
            'VOLVO', 'SCANIA', 'MERCEDES-BENZ', 'FREIGHTLINER', 'KENWORTH',
            'PETERBILT', 'INTERNATIONAL', 'ISUZU', 'HINO', 'MITSUBISHI',
            'MAN', 'DAF', 'IVECO', 'MACK', 'HYUNDAI', 'DONGFENG', 'FOTON', 
            'UD TRUCKS', 'TATA', 'JAC', 'SINOTRUK', 'AUMAN', 'CAMC', 'TOYOTA', 
            'NISSAN', 'FORD', 'CHEVROLET', 'MAZDA', 'KIA', 'SUZUKI', 'HONDA', 
            'RENAULT', 'PEUGEOT', 'CITROEN', 'FIAT', 'ALFA ROMEO', 'LADA', 
            'GAZ', 'UAZ', 'ZIL', 'URAL',
        ];
    }

    public static function getModels(): array
    {
        return [
            'FH16', 'R-SERIES', 'ACTROS', 'CASDIA', 'W900', 'MODEL 389',
            'LONESTAR', 'NPR', '500 SERIES', 'CANTER', 'TGX', 'XF',
            'EUROCARGO', 'ANTHEM', 'MIGHTY', 'AUMAN', 'VNL', 'FUSO',
            'UD', 'TATA', 'JAC', 'SINOTRUK', 'CAMC', 'TOYOTA', 'NISSAN',
            'FORD', 'CHEVROLET', 'MAZDA', 'KIA', 'SUZUKI', 'HONDA', 
            'RENAULT', 'PEUGEOT', 'CITROEN', 'FIAT',
        ];
    }

    public static function getColors(): array
    {
        return ['BLANCO', 'NEGRO', 'GRIS', 'PLATEADO', 'ROJO', 'AZUL', 'VERDE', 'AMARILLO', 'MARRÓN'];
    }
}
