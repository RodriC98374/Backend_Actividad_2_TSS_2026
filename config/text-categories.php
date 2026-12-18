<?php

/*
 * Clasificación de respuestas escritas en categorías, para poder graficarlas.
 * Revisable por el equipo: cada categoría tiene palabras clave (sin tildes, en minúsculas).
 * Una respuesta puede caer en varias categorías; si no coincide con ninguna queda «Sin clasificar»
 * y se ve en la lista de respuestas para revisarla. Las palabras de 3 letras o menos (ia, ai, git…)
 * solo cuentan como palabra completa; las demás como parte del texto («ciber» encuentra «ciberseguridad»).
 */
return [
    // E10: nuevas áreas de conocimiento que piden los empleadores (I3.9).
    'E10' => [
        'ia' => ['Inteligencia artificial', ['inteligencia artificial', 'inteligente artificial', 'inteligencia artifical', 'inteligencua', 'ia', 'ai', 'agentes', 'agentica', 'prompt', 'machine learning', 'maching learning', 'mlops']],
        'ciberseguridad' => ['Ciberseguridad', ['ciber', 'seguridad informatica', 'seguridad de sistemas', 'seguridad de la informacion', 'forense', 'forence', 'proteccion de datos']],
        'datos' => ['Datos y analítica', ['datos', 'big data', 'data warehouse', 'analitica', 'a alisos se datos']],
        'nube' => ['Nube e infraestructura', ['nube', 'cloud', 'aws', 'infraestructura', 'devops']],
        'software' => ['Ingeniería y arquitectura de software', ['ingenieria de software', 'desarrollo de software', 'arquitectura', 'api', 'apis', 'microservicios', 'movil', 'product owner', 'crud', 'aplicaciones']],
        'automatizacion' => ['Automatización e IoT', ['automatizacion', 'iot', 'industrial']],
        'negocio' => ['Negocio y transformación digital', ['negocio', 'transformacion digital', 'marketing', 'redes sociales', 'blockchain', 'crm', 'procesos', 'salud', 'hl7', 'fhir']],
        'adaptacion' => ['Adaptación y habilidades', ['adaptarse', 'habilidades blandas', 'especializacion', 'competir']],
    ],
    // E11: herramientas tecnológicas que deberían manejar los titulados (I3.14).
    'E11' => [
        'ia' => ['Herramientas de IA', ['inteligencia artificial', 'ia', 'ai', 'claude', 'copilot', 'cursor', 'codex', 'antigravity', 'agentes', 'mcp', 'prompt', 'promts', 'kiro', 'opencode', 'qodo', 'pinecone', 'aprendizaje automatico', 'machine learning', 'maching learning', 'ml', 'generativa', 'cloud code']],
        'lenguajes' => ['Lenguajes y frameworks', ['python', 'phyton', 'java', 'kotlin', 'c#', 'c++', 'rust', 'react', 'next', 'flutter', 'spring', 'tailwind', 'lenguajes', 'programacion', 'framework', 'reflex', 'web', 'backend', 'movil']],
        'bases_datos' => ['Bases de datos', ['sql', 'postgre', 'oracle', 'mysql', 'base de datos', 'bases de datos', 'bd', 'supabase']],
        'devops_nube' => ['DevOps y nube', ['docker', 'contenedores', 'kubernetes', 'terraform', 'github actions', 'gitlab', 'devops', 'aws', 'azure', 'nube', 'cloud computing', 'vercel', 'servidores', 'linux']],
        'desarrollo' => ['Entornos, versiones y gestión ágil', ['git', 'github', 'jira', 'trello', 'agil', 'postman', 'playwright', 'playright', 'visual code', 'vs code', 'visual studio', 'jet brains', 'entornos de desarrollo', 'entornos modernos']],
        'datos' => ['Análisis de datos y BI', ['analisis de datos', 'ciencia de datos', 'power bi', 'pandas']],
        'ciberseguridad' => ['Ciberseguridad', ['ciber', 'seguridad']],
        'sistemas_negocio' => ['Sistemas de gestión y otros', ['bpm', 'crm', 'ventas', 'contable', 'bim', 'biometrico', 'software libre', 'digital twins', 'redes']],
        'actitud' => ['Actitud y criterio (no herramientas)', ['ganas de trabajar', 'trabajo en grupo', 'oratoria', 'criterio', 'comunicacion']],
    ],
    // E12: habilidades y competencias que deben desarrollar (I3.15).
    'E12' => [
        'equipo' => ['Trabajo en equipo', ['trabajo en equipo', 'equipos', 'trabajo en grupo', 'colaboracion', 'relaciones personales', 'compartir conocimientos', 'empatia']],
        'comunicacion' => ['Comunicación', ['comunicacion', 'expresar', 'expresion', 'oratoria', 'ingles', 'escucha', 'asertiva', 'aceetiva', 'presentacion de ideas', 'venderse']],
        'pensamiento' => ['Resolución de problemas y pensamiento crítico', ['resolucion de problemas', 'pensamiento critico', 'analisis de problemas', 'abstraccion', 'logica', 'logico', 'analitico', 'diagnostico', 'pensamiento de producto', 'decisiones', 'desiciones', 'planificacion']],
        'aprendizaje' => ['Aprendizaje y adaptación', ['aprender', 'aprendizaje', 'adaptacion', 'adaptabilidad', 'actualizacion', 'actualizarse', 'actualizado', 'autodidacta', 'nuevas tecnologias', 'formacion continua', 'flexibilidad', 'versatilidad', 'investigacion', 'innovacion', 'inovacion', 'multitask']],
        'actitud' => ['Responsabilidad y actitud', ['responsabilidad', 'responsabilida', 'proactividad', 'iniciativa', 'compromiso', 'disciplina', 'respeto', 'constancia', 'dedicacion', 'confiabilidad', 'seriedad', 'resiliencia', 'ganas', 'eficiencia', 'bajo presion', 'atencion al detalle', 'cultura de segu', 'metas']],
        'blandas' => ['Habilidades blandas (en general)', ['habilidades blandas', 'soft skills', 'skills', 'habilidades interpersonales']],
        'tecnicas' => ['Competencias técnicas', ['ia', 'inteligencia artificial', 'ciber', 'seguridad', 'devops', 'arquitectura', 'bases de datos', 'redes', 'servidores', 'programacion', 'desarrollo', 'software', 'agentes', 'pruebas', 'tecnicas', 'tecnico', 'hardware']],
        'negocio' => ['Clientes y negocio', ['cliente', 'negocio', 'necesidades', 'requerimientos', 'ventas', 'marketing', 'gestion', 'logistica', 'inventarios']],
    ],
    // T37: «otro rubro» que escribieron los titulados (I3.3).
    'T37' => [
        'tecnologia' => ['Tecnología y servicios informáticos', ['soporte', 'ciber', 'data', 'backend', 'desarrollo', 'software', 'tecnologias de la informacion', 'informatica', 'sistemas', 'inteligencia', 'cableado', 'procesamiento', 'calidad', 'ti']],
        'publico' => ['Sector público y gobierno', ['gobierno', 'gubernamental', 'publica', 'municipal']],
        'finanzas' => ['Banca y finanzas', ['banco', 'banca']],
        'educacion_social' => ['Educación, ONG y voluntariado', ['ensenanza', 'ong', 'voluntariado']],
        'otros_sectores' => ['Otros sectores productivos', ['construccion', 'energia', 'gastronomia', 'logistica', 'importacion', 'administracion', 'servicio', 'freelancer', 'seguridad']],
    ],
];
